<?php

namespace App\Modules\Pos;

use App\Core\Audit\Audit;
use App\Core\Http\ApiResponse;
use App\Core\Http\RuleViolation;
use App\Modules\Business\Branch;
use App\Modules\Integrations\Notifier;
use App\Modules\Integrations\Webhooks;
use App\Modules\Staff\Employee;
use App\Modules\Users\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Shifts, cash movements and cash-up (docs/m10-spec.md §1). */
class ShiftController
{
    private const MONEY = ['numeric', 'max:9999999999.99', 'decimal:0,2'];

    public function __construct(private PosService $pos, private ShiftService $shifts, private Presenter $present) {}

    /** Own shifts; pos.shift.view_all sees every shift of the branch. ?status=open|closed, ?user_id= (view_all). */
    public function index(Request $request, Branch $branch): JsonResponse
    {
        $user = $request->user();
        $this->pos->authorize($user, 'pos.shift', $branch);
        $data = $request->validate(['status' => ['sometimes', Rule::in([Shift::OPEN, Shift::CLOSED])], 'user_id' => ['sometimes', 'uuid']]);
        $all = $this->pos->allows($user, 'pos.shift.view_all', $branch);

        $rows = Shift::query()->where('branch_id', $branch->id)
            ->when(! $all, fn ($q) => $q->where('user_id', $user->id))
            ->when($all && isset($data['user_id']), fn ($q) => $q->where('user_id', $data['user_id']))
            ->when(isset($data['status']), fn ($q) => $q->where('status', $data['status']))
            ->orderByDesc('opened_at')->limit(100)->get();

        return ApiResponse::ok($rows->map(fn (Shift $s) => $this->row($s))->all());
    }

    /** The caller's open shift on this branch (null when none): the POS asks before the first cash payment. */
    public function current(Request $request, Branch $branch): JsonResponse
    {
        $this->pos->authorize($request->user(), 'pos.shift', $branch);
        $shift = Shift::query()->where('branch_id', $branch->id)->where('user_id', $request->user()->id)->where('status', Shift::OPEN)->first();

        return ApiResponse::ok($shift ? $this->row($shift) + ['totals' => $this->totals($shift)] : null);
    }

    public function store(Request $request, Branch $branch): JsonResponse
    {
        $user = $request->user();
        $this->pos->authorize($user, 'pos.shift', $branch);
        $data = $request->validate(['cash_drawer_id' => ['required', 'uuid'], 'opening_float' => ['required', 'gte:0', ...self::MONEY]]);

        $shift = PosService::db()->transaction(function () use ($user, $branch, $data) {
            $drawer = CashDrawer::query()->where('branch_id', $branch->id)->findOrFail($data['cash_drawer_id']);
            if (! $drawer->active) {
                throw new RuleViolation('drawer_inactive', 'This cash drawer is not active.');
            }
            if (Shift::query()->where('status', Shift::OPEN)->where(fn ($q) => $q->where('cash_drawer_id', $drawer->id)->orWhere('user_id', $user->id))->exists()) {
                throw $this->conflict();
            }
            try {
                $shift = PosService::db()->transaction(fn () => Shift::create([
                    'branch_id' => $branch->id, 'cash_drawer_id' => $drawer->id, 'user_id' => $user->id,
                    'employee_id' => Employee::query()->where('user_id', $user->id)->value('id'),
                    'opened_at' => now(), 'opening_float' => Money::str($data['opening_float']), 'status' => Shift::OPEN,
                ]));
            } catch (QueryException $e) {
                // The partial unique indexes decide a race between two opens.
                throw $e->getCode() === '23505' ? $this->conflict() : $e;
            }
            Audit::record('shift_opened', $shift, null, ['cash_drawer_id' => $drawer->id, 'opening_float' => $shift->opening_float], $branch->id);

            return $shift;
        });

        return ApiResponse::ok($this->row($shift->refresh()), 'Shift opened', 201);
    }

    public function movement(Request $request, Branch $branch, string $shift): JsonResponse
    {
        $user = $request->user();
        $this->pos->authorize($user, 'pos.shift', $branch);
        $data = $request->validate([
            'type' => ['required', Rule::in(['in', 'out'])], 'amount' => ['required', 'gt:0', ...self::MONEY],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
        ]);

        $move = PosService::db()->transaction(function () use ($user, $branch, $shift, $data) {
            $model = $this->find($user, $branch, $shift, true);
            if ($model->status !== Shift::OPEN) {
                throw new RuleViolation('shift_closed', 'This shift is closed.', 409);
            }
            // Aegis M10a: only the owner moves cash; a manager with pos.shift.approve may override, audited apart.
            $override = $model->user_id !== $user->id;
            if ($override && ! $this->pos->allows($user, 'pos.shift.approve', $branch)) {
                throw new RuleViolation('shift_not_owned', 'Only the cashier who opened this shift can record cash in or out.', 403);
            }
            $move = CashMovement::create([
                'shift_id' => $model->id, 'type' => $data['type'], 'amount' => Money::str($data['amount']),
                'reason' => $data['reason'], 'user_id' => $user->id,
            ]);
            Audit::created($move, $branch->id);
            if ($override) {
                Audit::record('shift_movement_override', $model, null, [
                    'movement_id' => $move->id, 'type' => $move->type, 'amount' => $move->amount, 'reason' => $move->reason,
                    'by' => $user->id, 'shift_owner' => $model->user_id,
                ], $branch->id);
            }

            return $move;
        });

        return ApiResponse::ok($this->movementRow($move->refresh()), 'Cash movement recorded', 201);
    }

    /** Decision 5 / H2: a variance above the branch threshold needs pos.shift.approve and a reason. */
    public function close(Request $request, Branch $branch, string $shift): JsonResponse
    {
        $user = $request->user();
        $this->pos->authorize($user, 'pos.shift', $branch);
        $data = $request->validate([
            'counted_cash' => ['required', 'gte:0', ...self::MONEY],
            'variance_reason' => ['nullable', 'string', 'min:3', 'max:255'],
        ]);

        $model = PosService::db()->transaction(function () use ($user, $branch, $shift, $data) {
            $model = $this->find($user, $branch, $shift, true);
            if ($model->status !== Shift::OPEN) {
                throw new RuleViolation('shift_closed', 'This shift is already closed.', 409);
            }
            $closedAt = now();
            $totals = $this->shifts->totals($model, $closedAt);
            $counted = Money::round(Money::of($data['counted_cash']));
            $variance = $counted->minus($totals['expected']);
            $limit = Money::of($branch->cash_variance_threshold ?? '500');
            $needsApproval = $variance->abs()->isGreaterThan($limit);
            if ($needsApproval && ! $this->pos->allows($user, 'pos.shift.approve', $branch)) {
                throw new RuleViolation('variance_approval_required', "The cash is {$variance} off, above the branch limit of {$limit}. A manager must close this shift.");
            }
            if ($needsApproval && empty($data['variance_reason'])) {
                throw new RuleViolation('variance_reason_required', 'Give a reason for the cash variance.');
            }
            $old = ['status' => Shift::OPEN];
            $model->fill([
                'status' => Shift::CLOSED, 'closed_at' => $closedAt, 'closed_by' => $user->id,
                'expected_cash' => (string) $totals['expected'], 'counted_cash' => (string) $counted, 'variance' => (string) $variance,
                'variance_reason' => $data['variance_reason'] ?? null, 'approved_by' => $needsApproval ? $user->id : null,
            ])->save();
            Audit::record('shift_closed', $model, $old, [
                'status' => Shift::CLOSED, 'expected_cash' => $model->expected_cash, 'counted_cash' => $model->counted_cash,
                'variance' => $model->variance, 'variance_reason' => $model->variance_reason,
            ], $branch->id);
            // M14b: every close is a `shift.closed` webhook; a variance above the limit also notifies (shift_variance).
            $info = ['shift_id' => $model->id, 'expected_cash' => Money::str(Money::of($model->expected_cash)), 'counted_cash' => Money::str(Money::of($model->counted_cash)),
                'variance' => Money::str(Money::of($model->variance)), 'needs_approval' => $needsApproval];
            app(Webhooks::class)->emit('shift.closed', $info + ['branch_id' => $branch->id]);
            if ($needsApproval) {
                app(Notifier::class)->event('shift_variance', "Shift closed {$info['variance']} off", "A shift at {$branch->name} closed with a cash variance of {$info['variance']}.", $info, $branch->id);
            }
            if ($needsApproval) {
                Audit::record('shift_variance_approved', $model, null, ['approved_by' => $user->id, 'variance' => $model->variance], $branch->id);
            }

            return $model;
        });

        return ApiResponse::ok($this->report($model->refresh()), 'Shift closed');
    }

    public function show(Request $request, Branch $branch, string $shift): JsonResponse
    {
        $this->pos->authorize($request->user(), 'pos.shift', $branch);

        return ApiResponse::ok($this->report($this->find($request->user(), $branch, $shift)));
    }

    /** Cash-up report: per method, movements, expected vs counted, post-close adjustments. */
    private function report(Shift $shift): array
    {
        $payments = Payment::query()->where('shift_id', $shift->id)->where('status', 'completed')
            ->selectRaw('method, count(*) as n, coalesce(sum(amount), 0) as total')->groupBy('method')->get();
        $refunds = Refund::query()->where('shift_id', $shift->id)
            ->selectRaw('method, count(*) as n, coalesce(sum(amount), 0) as total')->groupBy('method')->get();
        $late = $shift->closed_at ? Payment::query()->where('shift_id', $shift->id)->where('method', 'cash')->where('status', 'completed')
            ->where('received_at', '>', $shift->closed_at)->orderBy('received_at')->get() : collect();

        return $this->row($shift) + [
            'totals' => $this->totals($shift),
            'payments_by_method' => $payments->map(fn ($r) => ['method' => $r->method, 'count' => (int) $r->n, 'total' => Money::str($r->total)])->values()->all(),
            'refunds_by_method' => $refunds->map(fn ($r) => ['method' => $r->method, 'count' => (int) $r->n, 'total' => Money::str($r->total)])->values()->all(),
            'movements' => $shift->movements()->get()->map(fn (CashMovement $m) => $this->movementRow($m))->all(),
            'post_close_adjustments' => $late->map(fn (Payment $p) => [
                'payment_id' => $p->id, 'order_id' => $p->order_id, 'amount' => $p->amount, 'received_at' => $p->received_at?->toIso8601String(), 'is_offline' => (bool) $p->is_offline,
            ])->all(),
        ];
    }

    private function totals(Shift $shift): array
    {
        return array_map(fn ($v) => (string) $v, $this->shifts->totals($shift));
    }

    /** Own shift, or any shift of the branch with pos.shift.view_all; others are 404 so ids do not leak. */
    private function find(User $user, Branch $branch, string $id, bool $lock = false): Shift
    {
        $q = Shift::query()->where('branch_id', $branch->id);
        if (! $this->pos->allows($user, 'pos.shift.view_all', $branch)) {
            $q->where('user_id', $user->id);
        }

        return ($lock ? $q->lockForUpdate() : $q)->findOrFail($id);
    }

    private function conflict(): RuleViolation
    {
        return new RuleViolation('shift_already_open', 'This drawer or this user already has an open shift.', 409);
    }

    private function row(Shift $s): array
    {
        return [
            'id' => $s->id, 'branch_id' => $s->branch_id, 'cash_drawer_id' => $s->cash_drawer_id, 'user' => $this->present->user($s->user_id),
            'status' => $s->status, 'opened_at' => $s->opened_at?->toIso8601String(), 'opening_float' => $s->opening_float,
            'closed_at' => $s->closed_at?->toIso8601String(), 'closed_by' => $this->present->user($s->closed_by),
            'expected_cash' => $s->expected_cash, 'counted_cash' => $s->counted_cash, 'variance' => $s->variance,
            'variance_reason' => $s->variance_reason, 'approved_by' => $this->present->user($s->approved_by),
        ];
    }

    private function movementRow(CashMovement $m): array
    {
        return ['id' => $m->id, 'type' => $m->type, 'amount' => $m->amount, 'reason' => $m->reason, 'user' => $this->present->user($m->user_id), 'created_at' => $m->created_at?->toIso8601String()];
    }
}
