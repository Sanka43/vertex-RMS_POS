<?php

namespace App\Modules\Finance;

use App\Core\Audit\Audit;
use App\Core\Authorization\Access;
use App\Core\Http\ApiResponse;
use App\Core\Http\RuleViolation;
use App\Modules\Business\Branch;
use App\Modules\Pos\Money;
use App\Modules\Pos\PosService;
use App\Modules\Reports\Csv;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reconciliation, VAT/SSCL summary, accounting journal + account mapping, day/month close (docs/m12-spec.md decisions 10, 12-14, §c).
 */
class FinanceController
{
    public function __construct(private Access $access, private FinanceService $finance) {}

    public function reconciliation(Request $request, Branch $branch): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'finance.view', $branch);
        $date = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']])['date'] ?? FinanceService::today($branch);

        return ApiResponse::ok(['date' => $date, 'day_closed' => FinanceService::isDayClosed($branch->id, $date), 'rows' => $this->finance->reconciliation($branch, $date)]);
    }

    /** Store the count (card: entered settlement; cash: from cash-up) and mark reconciled or back to open. The snapshot is stored. */
    public function reconcile(Request $request, Branch $branch, string $date, string $method): JsonResponse
    {
        $user = $request->user();
        $this->access->authorizeBranch($user, 'finance.reconcile', $branch);
        $data = $request->validate(['counted' => [Rule::requiredIf($method !== 'cash'), 'nullable', 'decimal:0,2', 'gte:0', 'max:9999999999'],
            'note' => ['nullable', 'string', 'max:255'], 'status' => ['required', 'in:open,reconciled']]);
        if ($date > FinanceService::today($branch)) {
            throw new RuleViolation('date_in_future', 'That day has not happened yet.', 422);
        }
        $row = PosService::db()->transaction(function () use ($branch, $date, $method, $data, $user) {
            FinanceService::assertOpen($branch, $date);
            $live = collect($this->finance->reconciliation($branch, $date))->firstWhere('method', $method);
            if ($method === 'cash') {
                if ($live['open_shifts'] > 0) {
                    throw new RuleViolation('open_shifts_exist', 'Close every shift of that day before reconciling cash.', 409);
                }
                $counted = Money::of($live['counted']);
            } else {
                $counted = Money::round(Money::of($data['counted']));
            }
            $expected = Money::of($live['live_expected']);
            $r = PaymentReconciliation::query()->where('branch_id', $branch->id)->where('business_date', $date)->where('method', $method)->lockForUpdate()->first()
                ?? new PaymentReconciliation(['business_id' => $branch->business_id, 'branch_id' => $branch->id, 'business_date' => $date, 'method' => $method]);
            $old = $r->exists ? $r->only(['expected', 'counted', 'variance', 'status']) : null;
            $reconciled = $data['status'] === 'reconciled';
            $r->fill(['expected' => Money::str($expected), 'counted' => Money::str($counted), 'variance' => Money::str($counted->minus($expected)),
                'status' => $data['status'], 'note' => $data['note'] ?? $r->note,
                'reconciled_by' => $reconciled ? $user->id : null, 'reconciled_at' => $reconciled ? now() : null])->save();
            Audit::record('reconciliation.'.$data['status'], $r, $old, $r->only(['business_date', 'method', 'expected', 'counted', 'variance', 'status', 'note']), $branch->id);

            return $r;
        });

        return ApiResponse::ok(collect($this->finance->reconciliation($branch, $date))->firstWhere('method', $method), 'Reconciliation saved.');
    }

    public function taxSummary(Request $request): JsonResponse|Response
    {
        $s = $this->finance->scope($request);
        $rows = $this->finance->taxSummary($s['branch_ids'], $s['from'], $s['to']);
        if ($s['csv']) {
            $names = Branch::query()->whereIn('id', $s['branch_ids'])->orderBy('name')->pluck('name')->all();

            return Csv::download("tax-summary-{$s['from']}-{$s['to']}.csv", ['from' => $s['from'], 'to' => $s['to'], 'branches' => $names],
                array_map(fn ($r) => [...$r, 'inclusive' => $r['inclusive'] ? 'yes' : 'no'], $rows));
        }

        return ApiResponse::ok(['from' => $s['from'], 'to' => $s['to'], 'rows' => $rows,
            'input_vat' => Money::str(Expense::query()->whereIn('branch_id', $s['branch_ids'])->where('status', 'approved')
                ->whereBetween('business_date', [$s['from'], $s['to']])->sum('input_vat'))]);
    }

    public function journal(Request $request, Branch $branch): JsonResponse|Response
    {
        $this->access->authorizeBranch($request->user(), 'finance.export', $branch);
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d'], 'format' => ['nullable', 'in:json,csv']]);
        $j = $this->finance->journal($branch, $data['date']);
        if (($data['format'] ?? 'json') === 'csv') {
            Audit::record('finance.journal_exported', $branch, null, ['date' => $data['date'], 'unmapped' => $j['unmapped']], $branch->id);

            return Csv::download("journal-{$data['date']}.csv", ['from' => $data['date'], 'to' => $data['date'], 'branches' => [$branch->name]], $j['lines']);
        }

        return ApiResponse::ok($j['lines'], 'OK', 200, ['unmapped' => $j['unmapped']]);
    }

    public function mappings(Request $request): JsonResponse
    {
        $biz = $this->finance->business($request->user(), 'finance.view', $request->query('business_id'));

        return ApiResponse::ok(AccountMapping::query()->where('business_id', $biz)->orderBy('mapping_key')->get(['mapping_key', 'account_code', 'account_name']));
    }

    /** Upsert mappings; an empty account_code removes one. Keys: sales:category:{uuid}, tax:{name}, payment:{method}, expense:category:{uuid}, ... */
    public function saveMappings(Request $request): JsonResponse
    {
        $data = $request->validate(['business_id' => ['nullable', 'uuid'], 'mappings' => ['required', 'array', 'min:1', 'max:500'],
            'mappings.*.mapping_key' => ['required', 'string', 'max:120', 'regex:/^(sales:category:[0-9a-f-]{36}|sales:uncategorised|sales:inclusive_tax|tax:[^\s].{0,100}|service_charge|discount|delivery|rounding|refunds|payment:(cash|card)|expense:category:[0-9a-f-]{36}|source:(petty_cash|bank|card))$/'],
            'mappings.*.account_code' => ['nullable', 'string', 'max:30'], 'mappings.*.account_name' => ['nullable', 'string', 'max:120']]);
        $biz = $this->finance->business($request->user(), 'finance.export', $data['business_id'] ?? null);
        PosService::db()->transaction(function () use ($data, $biz) {
            foreach ($data['mappings'] as $m) {
                $q = AccountMapping::query()->where('business_id', $biz)->where('mapping_key', $m['mapping_key']);
                $row = $q->first();
                $old = $row?->only(['mapping_key', 'account_code', 'account_name']);
                if (trim((string) ($m['account_code'] ?? '')) === '') {
                    if ($row) {
                        $row->delete();
                        Audit::record('finance.mapping_removed', $row, $old, null);
                    }

                    continue;
                }
                $row = AccountMapping::updateOrCreate(['business_id' => $biz, 'mapping_key' => $m['mapping_key']],
                    ['account_code' => trim($m['account_code']), 'account_name' => $m['account_name'] ?? null]);
                Audit::record('finance.mapping_saved', $row, $old, $row->only(['mapping_key', 'account_code', 'account_name']));
            }
        });

        return ApiResponse::ok(AccountMapping::query()->where('business_id', $biz)->orderBy('mapping_key')->get(['mapping_key', 'account_code', 'account_name']), 'Mappings saved.');
    }

    public function settings(Request $request, Branch $branch): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'finance.close', $branch);
        $data = $request->validate(['expense_approval_threshold' => ['required', 'decimal:0,2', 'gte:0', 'max:9999999999']]);
        $old = ['expense_approval_threshold' => $branch->expense_approval_threshold];
        $branch->expense_approval_threshold = Money::str($data['expense_approval_threshold']);
        $branch->save();
        Audit::record('finance.settings_updated', $branch, $old, ['expense_approval_threshold' => $branch->expense_approval_threshold], $branch->id);

        return ApiResponse::ok(['expense_approval_threshold' => $branch->expense_approval_threshold], 'Settings saved.');
    }

    public function closes(Request $request, Branch $branch): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'finance.view', $branch);

        return ApiResponse::ok(FinanceDayClose::query()->where('branch_id', $branch->id)->orderByDesc('business_date')->orderByDesc('closed_at')->limit(400)->get()
            ->map(fn ($c) => ['id' => $c->id, 'business_date' => $c->business_date->toDateString(), 'closed_by' => $c->closed_by, 'closed_at' => (string) $c->closed_at,
                'reopened_by' => $c->reopened_by, 'reopened_at' => $c->reopened_at ? (string) $c->reopened_at : null, 'reopen_reason' => $c->reopen_reason])->all());
    }

    /** Decision 14: lock a branch-day. Needs every shift opened on/before it closed and no pending expense. */
    public function closeDay(Request $request, Branch $branch): JsonResponse
    {
        $user = $request->user();
        $this->access->authorizeBranch($user, 'finance.close', $branch);
        $date = $request->validate(['date' => ['required', 'date_format:Y-m-d']])['date'];
        if ($date > FinanceService::today($branch)) {
            throw new RuleViolation('date_in_future', 'That day has not happened yet.', 422);
        }
        $c = PosService::db()->transaction(function () use ($branch, $date, $user) {
            Branch::query()->whereKey($branch->id)->lockForUpdate()->first();
            if (FinanceService::isDayClosed($branch->id, $date)) {
                throw new RuleViolation('day_closed', 'That day is already closed.', 409);
            }
            $open = (int) PosService::db()->selectOne("SELECT count(*) AS n FROM shifts s JOIN branches br ON br.id = s.branch_id WHERE s.branch_id = ? AND s.status = 'open'
                AND (s.opened_at AT TIME ZONE br.timezone)::date <= ?", [$branch->id, $date])->n;
            if ($open > 0) {
                throw new RuleViolation('open_shifts_exist', 'Close every shift of that day first.', 409, ['open_shifts' => $open]);
            }
            if (Expense::query()->where('branch_id', $branch->id)->where('business_date', $date)->where('status', 'pending')->exists()) {
                throw new RuleViolation('pending_expenses', 'Approve or reject the pending expenses of that day first.', 409);
            }
            $c = FinanceDayClose::create(['business_id' => $branch->business_id, 'branch_id' => $branch->id, 'business_date' => $date, 'closed_by' => $user->id, 'closed_at' => now()]);
            Audit::record('finance.day_closed', $c, null, ['business_date' => $date], $branch->id);

            return $c;
        });

        return ApiResponse::ok(['id' => $c->id, 'business_date' => $date], 'Day closed.', 201);
    }

    public function reopenDay(Request $request, Branch $branch, string $date): JsonResponse
    {
        $user = $request->user();
        $this->access->authorizeBranch($user, 'finance.reopen', $branch);
        $reason = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:255']])['reason'];
        PosService::db()->transaction(function () use ($branch, $date, $user, $reason) {
            if (FinanceService::isMonthClosed($branch->business_id, $date)) {
                throw new RuleViolation('month_closed', 'Reopen the month first.', 409);
            }
            $c = FinanceDayClose::query()->where('branch_id', $branch->id)->where('business_date', $date)->whereNull('reopened_at')->lockForUpdate()->first()
                ?? throw new RuleViolation('day_not_closed', 'That day is not closed.', 409);
            $c->fill(['reopened_by' => $user->id, 'reopened_at' => now(), 'reopen_reason' => $reason])->save();
            Audit::record('finance.day_reopened', $c, ['reopened_at' => null], ['business_date' => $date, 'reason' => $reason], $branch->id);
        });

        return ApiResponse::ok(['business_date' => $date], 'Day reopened.');
    }

    public function monthCloses(Request $request): JsonResponse
    {
        $biz = $this->finance->business($request->user(), 'finance.view', $request->query('business_id'));

        return ApiResponse::ok(FinanceMonthClose::query()->where('business_id', $biz)->orderByDesc('month')->limit(120)->get()
            ->map(fn ($c) => ['id' => $c->id, 'month' => substr($c->month->toDateString(), 0, 7), 'closed_by' => $c->closed_by, 'closed_at' => (string) $c->closed_at,
                'reopened_at' => $c->reopened_at ? (string) $c->reopened_at : null, 'reopen_reason' => $c->reopen_reason])->all());
    }

    /** Decision 14: a month closes once it has ended and every branch-day in it (from the branch's creation) is closed. */
    public function closeMonth(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate(['month' => ['required', 'date_format:Y-m'], 'business_id' => ['nullable', 'uuid']]);
        $biz = $this->finance->business($user, 'finance.close', $data['business_id'] ?? null);
        $start = CarbonImmutable::parse($data['month'].'-01');
        $end = $start->endOfMonth()->startOfDay();
        $c = PosService::db()->transaction(function () use ($biz, $start, $end, $user) {
            $branches = Branch::query()->where('business_id', $biz)->lockForUpdate()->get();
            $missing = [];
            foreach ($branches as $b) {
                $this->access->authorizeBranch($user, 'finance.close', $b);
                if ($end->toDateString() >= FinanceService::today($b)) {
                    throw new RuleViolation('month_not_ended', 'The month has not ended yet.', 422);
                }
                $first = max($start->toDateString(), CarbonImmutable::parse($b->created_at)->setTimezone($b->timezone)->toDateString());
                $closed = FinanceDayClose::query()->where('branch_id', $b->id)->whereNull('reopened_at')->whereBetween('business_date', [$first, $end->toDateString()])
                    ->pluck('business_date')->map(fn ($d) => $d->toDateString())->all();
                for ($d = CarbonImmutable::parse($first); $d->lte($end); $d = $d->addDay()) {
                    if (! in_array($d->toDateString(), $closed, true)) {
                        $missing[] = ['branch_id' => $b->id, 'branch' => $b->name, 'date' => $d->toDateString()];
                    }
                }
            }
            if ($missing) {
                throw new RuleViolation('days_not_closed', 'Close every branch-day of the month first.', 409, ['missing' => array_slice($missing, 0, 100), 'count' => count($missing)]);
            }
            if (FinanceService::isMonthClosed($biz, $start->toDateString())) {
                throw new RuleViolation('month_closed', 'That month is already closed.', 409);
            }
            $c = FinanceMonthClose::create(['business_id' => $biz, 'month' => $start->toDateString(), 'closed_by' => $user->id, 'closed_at' => now()]);
            Audit::record('finance.month_closed', $c, null, ['month' => $start->format('Y-m')]);

            return $c;
        });

        return ApiResponse::ok(['id' => $c->id, 'month' => $start->format('Y-m')], 'Month closed.', 201);
    }

    public function reopenMonth(Request $request, string $month): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:255'], 'business_id' => ['nullable', 'uuid']]);
        $biz = $this->finance->business($user, 'finance.reopen', $data['business_id'] ?? null);
        PosService::db()->transaction(function () use ($biz, $month, $user, $data) {
            $c = FinanceMonthClose::query()->where('business_id', $biz)->where('month', $month.'-01')->whereNull('reopened_at')->lockForUpdate()->first()
                ?? throw new RuleViolation('month_not_closed', 'That month is not closed.', 409);
            $c->fill(['reopened_by' => $user->id, 'reopened_at' => now(), 'reopen_reason' => $data['reason']])->save();
            Audit::record('finance.month_reopened', $c, ['reopened_at' => null], ['month' => $month, 'reason' => $data['reason']]);
        });

        return ApiResponse::ok(['month' => $month], 'Month reopened.');
    }
}
