<?php

namespace App\Modules\Finance;

use App\Core\Audit\Audit;
use App\Core\Authorization\Access;
use App\Core\Http\ApiResponse;
use App\Core\Http\RuleViolation;
use App\Core\Tenant\TenantManager;
use App\Modules\Business\Branch;
use App\Modules\Pos\CashMovement;
use App\Modules\Pos\Money;
use App\Modules\Pos\PosService;
use App\Modules\Pos\Shift;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Expenses and petty cash (docs/m12-spec.md decision 11, §c). Over the branch threshold an expense waits for approval unless the
 * creator holds expenses.approve. Petty cash pays out on approval. A drawer expense is paid out of an open shift's drawer at once
 * (a cash_movements "out" on that shift) so it must be approved when recorded. Closed days refuse writes (`period_closed`).
 */
class ExpenseController
{
    public function __construct(private Access $access, private FinanceService $finance, private TenantManager $tenants) {}

    public function categories(Request $request): JsonResponse
    {
        $biz = $this->finance->business($request->user(), 'finance.view', $request->query('business_id'));

        return ApiResponse::ok(ExpenseCategory::query()->where('business_id', $biz)->orderBy('name')->get(['id', 'name', 'active']));
    }

    public function storeCategory(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'min:2', 'max:60'], 'business_id' => ['nullable', 'uuid']]);
        $biz = $this->finance->business($request->user(), 'expenses.manage', $data['business_id'] ?? null);
        if (ExpenseCategory::query()->where('business_id', $biz)->whereRaw('lower(name) = lower(?)', [$data['name']])->exists()) {
            throw new RuleViolation('category_exists', 'That category already exists.', 409);
        }
        $c = ExpenseCategory::create(['business_id' => $biz, 'name' => trim($data['name'])]);
        Audit::record('expense_category.created', $c, null, ['name' => $c->name]);

        return ApiResponse::ok($c->only(['id', 'name', 'active']), 'Category added.', 201);
    }

    public function updateCategory(Request $request, string $category): JsonResponse
    {
        $data = $request->validate(['name' => ['sometimes', 'string', 'min:2', 'max:60'], 'active' => ['sometimes', 'boolean']]);
        $c = ExpenseCategory::query()->whereIn('business_id', $this->finance->businessIds($request->user(), 'expenses.manage'))->findOrFail($category);
        $old = $c->only(['name', 'active']);
        $c->fill($data)->save();
        Audit::record('expense_category.updated', $c, $old, $c->only(['name', 'active']));

        return ApiResponse::ok($c->only(['id', 'name', 'active']), 'Category updated.');
    }

    public function index(Request $request, Branch $branch): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'finance.view', $branch);
        $data = $request->validate(['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'],
            'status' => ['nullable', Rule::in(Expense::STATUSES)], 'category_id' => ['nullable', 'uuid']]);
        $rows = Expense::query()->where('branch_id', $branch->id)
            ->when($data['from'] ?? null, fn ($q, $d) => $q->where('business_date', '>=', $d))->when($data['to'] ?? null, fn ($q, $d) => $q->where('business_date', '<=', $d))
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))->when($data['category_id'] ?? null, fn ($q, $c) => $q->where('category_id', $c))
            ->orderByDesc('business_date')->orderByDesc('created_at')->limit(1000)->get();

        return ApiResponse::ok(['rows' => $rows->map(fn ($e) => self::present($e))->all(), 'total_approved' => Money::str(Money::sum($rows->where('status', 'approved')->pluck('amount')->all()))]);
    }

    public function store(Request $request, Branch $branch): JsonResponse
    {
        $user = $request->user();
        $this->access->authorizeBranch($user, 'expenses.manage', $branch);
        $data = $request->validate([
            'business_date' => ['nullable', 'date_format:Y-m-d'], 'category_id' => ['required', 'uuid'], 'description' => ['required', 'string', 'min:3', 'max:200'],
            'supplier' => ['nullable', 'string', 'max:120'], 'amount' => ['required', 'decimal:0,2', 'gt:0', 'max:9999999999'],
            'input_vat' => ['nullable', 'decimal:0,2', 'gte:0', 'lte:amount'], 'payment_source' => ['required', Rule::in(Expense::SOURCES)],
            'shift_id' => ['required_if:payment_source,drawer', 'nullable', 'uuid'], 'receipt' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
        ]);
        $date = $data['business_date'] ?? FinanceService::today($branch);
        if ($date > FinanceService::today($branch)) {
            throw new RuleViolation('date_in_future', 'An expense cannot be dated in the future.', 422);
        }
        $amount = Money::round(Money::of($data['amount']));
        $canApprove = $this->access->allows($user, 'expenses.approve', $branch->business_id, $branch->id);
        $needsApproval = $amount->isGreaterThan(Money::of($branch->expense_approval_threshold)) && ! $canApprove;
        if ($data['payment_source'] === 'drawer' && $needsApproval) {
            throw new RuleViolation('approval_required', 'Over the approval limit: a manager must record this drawer payout.', 422);
        }
        $category = ExpenseCategory::query()->where('business_id', $branch->business_id)->where('active', true)->find($data['category_id'])
            ?? throw new RuleViolation('category_not_found', 'Choose an active expense category.', 422);

        $path = $request->file('receipt')?->store('receipts/'.$this->tenants->current()?->id.'/'.$branch->id, 'local');
        try {
            $e = PosService::db()->transaction(function () use ($branch, $data, $date, $amount, $needsApproval, $user, $category, $path) {
                FinanceService::assertOpen($branch, $date);
                $shift = null;
                if ($data['payment_source'] === 'drawer') {
                    if ($date !== FinanceService::today($branch)) {
                        throw new RuleViolation('drawer_today_only', 'A drawer payout is dated today.', 422);
                    }
                    $shift = Shift::query()->where('branch_id', $branch->id)->lockForUpdate()->find($data['shift_id']);
                    if (! $shift || $shift->status !== Shift::OPEN) {
                        throw new RuleViolation('shift_not_open', 'Choose an open shift for a drawer payout.', 422);
                    }
                }
                if ($data['payment_source'] === 'petty_cash' && ! $needsApproval) {
                    FinanceService::lockPettyCash($branch);
                }
                $e = Expense::create(['business_id' => $branch->business_id, 'branch_id' => $branch->id, 'business_date' => $date, 'category_id' => $category->id,
                    'description' => $data['description'], 'supplier' => $data['supplier'] ?? null, 'amount' => Money::str($amount),
                    'input_vat' => Money::str($data['input_vat'] ?? '0'), 'payment_source' => $data['payment_source'], 'shift_id' => $shift?->id,
                    'receipt_path' => $path, 'status' => $needsApproval ? 'pending' : 'approved', 'created_by' => $user->id,
                    'approved_by' => $needsApproval ? null : $user->id, 'approved_at' => $needsApproval ? null : now()]);
                if ($shift) {
                    $m = CashMovement::create(['shift_id' => $shift->id, 'type' => 'out', 'amount' => Money::str($amount), 'reason' => 'Expense: '.$data['description'], 'user_id' => $user->id]);
                    $e->cash_movement_id = $m->id;
                    $e->save();
                }
                if ($e->status === 'approved' && $e->payment_source === 'petty_cash') {
                    FinanceService::pettyMove($branch, $date, 'payout', $amount->negated(), 'Expense: '.$data['description'], $user->id, $e->id);
                }
                Audit::record('expense.created', $e, null, $e->only(['business_date', 'category_id', 'amount', 'payment_source', 'status', 'shift_id']), $branch->id);

                return $e;
            });
        } catch (\Throwable $t) {
            if ($path) {
                Storage::disk('local')->delete($path);
            }
            throw $t;
        }

        return ApiResponse::ok(self::present($e), $e->status === 'pending' ? 'Expense waiting for approval.' : 'Expense recorded.', 201);
    }

    public function decide(Request $request, Branch $branch, string $expense): JsonResponse
    {
        $user = $request->user();
        $this->access->authorizeBranch($user, 'expenses.approve', $branch);
        $data = $request->validate(['approve' => ['required', 'boolean'], 'reason' => ['required_if:approve,false', 'nullable', 'string', 'min:3', 'max:255']]);
        $e = PosService::db()->transaction(function () use ($branch, $data, $user, $expense) {
            $e = Expense::query()->where('branch_id', $branch->id)->lockForUpdate()->findOrFail($expense);
            if ($e->status !== 'pending') {
                throw new RuleViolation('expense_not_pending', 'This expense is not waiting for approval.', 409);
            }
            FinanceService::assertOpen($branch, $e->business_date->toDateString());
            if ($data['approve']) {
                if ($e->payment_source === 'petty_cash') {
                    FinanceService::lockPettyCash($branch);
                    FinanceService::pettyMove($branch, $e->business_date->toDateString(), 'payout', Money::of($e->amount)->negated(), 'Expense: '.$e->description, $user->id, $e->id);
                }
                $e->fill(['status' => 'approved', 'approved_by' => $user->id, 'approved_at' => now()]);
            } else {
                $e->fill(['status' => 'rejected', 'approved_by' => $user->id, 'approved_at' => now(), 'void_reason' => $data['reason']]);
            }
            $e->save();
            Audit::record($data['approve'] ? 'expense.approved' : 'expense.rejected', $e, ['status' => 'pending'], ['status' => $e->status, 'reason' => $data['reason'] ?? null], $branch->id);

            return $e;
        });

        return ApiResponse::ok(self::present($e), $data['approve'] ? 'Expense approved.' : 'Expense rejected.');
    }

    /** Void with reason. Petty cash is paid back into the float; a drawer payout cannot be voided (the cash left the drawer). */
    public function void(Request $request, Branch $branch, string $expense): JsonResponse
    {
        $user = $request->user();
        $this->access->authorizeBranch($user, 'expenses.manage', $branch);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']]);
        $e = PosService::db()->transaction(function () use ($branch, $data, $user, $expense) {
            $e = Expense::query()->where('branch_id', $branch->id)->lockForUpdate()->findOrFail($expense);
            if (! in_array($e->status, ['pending', 'approved'], true)) {
                throw new RuleViolation('expense_not_voidable', 'This expense is already rejected or void.', 409);
            }
            if ($e->payment_source === 'drawer') {
                throw new RuleViolation('expense_drawer_final', 'A drawer payout cannot be voided; record a cash-in on the shift instead.', 409);
            }
            FinanceService::assertOpen($branch, $e->business_date->toDateString());
            if ($e->status === 'approved' && $e->payment_source === 'petty_cash') {
                FinanceService::lockPettyCash($branch);
                FinanceService::pettyMove($branch, FinanceService::today($branch), 'reversal', Money::of($e->amount), 'Void: '.$data['reason'], $user->id, $e->id);
            }
            $old = $e->status;
            $e->fill(['status' => 'void', 'voided_by' => $user->id, 'voided_at' => now(), 'void_reason' => $data['reason']])->save();
            Audit::record('expense.voided', $e, ['status' => $old], ['status' => 'void', 'reason' => $data['reason']], $branch->id);

            return $e;
        });

        return ApiResponse::ok(self::present($e), 'Expense voided.');
    }

    public function receipt(Request $request, Branch $branch, string $expense): Response
    {
        $this->access->authorizeBranch($request->user(), 'finance.view', $branch);
        $e = Expense::query()->where('branch_id', $branch->id)->findOrFail($expense);
        if (! $e->receipt_path || ! Storage::disk('local')->exists($e->receipt_path)) {
            return ApiResponse::error('not_found', 'No receipt for this expense.', 404);
        }

        return Storage::disk('local')->download($e->receipt_path, 'receipt-'.$e->id.'.'.pathinfo($e->receipt_path, PATHINFO_EXTENSION));
    }

    public function pettyCash(Request $request, Branch $branch): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'finance.view', $branch);
        $rows = PettyCashMovement::query()->where('branch_id', $branch->id)->orderByDesc('created_at')->limit(200)->get();

        return ApiResponse::ok(['balance' => Money::str(FinanceService::pettyCashBalance($branch->id)),
            'movements' => $rows->map(fn ($m) => ['id' => $m->id, 'business_date' => $m->business_date->toDateString(), 'type' => $m->type, 'amount' => $m->amount,
                'balance_after' => $m->balance_after, 'expense_id' => $m->expense_id, 'reason' => $m->reason, 'created_by' => $m->created_by,
                'created_at' => $m->created_at->toIso8601String()])->all()]);
    }

    /** Top up the float (type top_up, amount > 0) or correct it after a count (type adjust, signed, approver only). */
    public function pettyCashMove(Request $request, Branch $branch): JsonResponse
    {
        $user = $request->user();
        $this->access->authorizeBranch($user, 'expenses.manage', $branch);
        $data = $request->validate(['type' => ['required', 'in:top_up,adjust'], 'amount' => ['required', 'decimal:0,2', 'not_in:0', 'min:-9999999999', 'max:9999999999'],
            'reason' => ['required', 'string', 'min:3', 'max:255']]);
        $amount = Money::round(Money::of($data['amount']));
        if ($data['type'] === 'top_up' && ! $amount->isPositive()) {
            throw new RuleViolation('amount_invalid', 'A top-up must be more than zero.', 422);
        }
        if ($data['type'] === 'adjust') {
            $this->access->authorizeBranch($user, 'expenses.approve', $branch);
        }
        $m = PosService::db()->transaction(function () use ($branch, $data, $amount, $user) {
            $date = FinanceService::today($branch);
            FinanceService::assertOpen($branch, $date);
            FinanceService::lockPettyCash($branch);
            $m = FinanceService::pettyMove($branch, $date, $data['type'], $amount, $data['reason'], $user->id);
            Audit::record('petty_cash.'.$data['type'], $m, null, ['amount' => $m->amount, 'balance_after' => $m->balance_after, 'reason' => $m->reason], $branch->id);

            return $m;
        });

        return ApiResponse::ok(['id' => $m->id, 'type' => $m->type, 'amount' => $m->amount, 'balance_after' => $m->balance_after], 'Petty cash updated.', 201);
    }

    public static function present(Expense $e): array
    {
        return ['id' => $e->id, 'branch_id' => $e->branch_id, 'business_date' => $e->business_date->toDateString(), 'category_id' => $e->category_id,
            'description' => $e->description, 'supplier' => $e->supplier, 'amount' => $e->amount, 'input_vat' => $e->input_vat,
            'payment_source' => $e->payment_source, 'shift_id' => $e->shift_id, 'has_receipt' => $e->receipt_path !== null, 'status' => $e->status,
            'created_by' => $e->created_by, 'approved_by' => $e->approved_by, 'approved_at' => $e->approved_at?->toIso8601String(),
            'voided_at' => $e->voided_at?->toIso8601String(), 'void_reason' => $e->void_reason, 'created_at' => $e->created_at?->toIso8601String()];
    }
}
