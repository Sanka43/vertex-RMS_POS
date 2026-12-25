<?php

namespace App\Modules\Finance;

use App\Core\Authorization\Access;
use App\Core\Http\RuleViolation;
use App\Modules\Business\Branch;
use App\Modules\Pos\Money;
use App\Modules\Reports\ReportQueries;
use App\Modules\Users\User;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Shared finance rules (docs/m12-spec.md decisions 10–14). */
class FinanceService
{
    public const METHODS = ['cash', 'card'];

    public function __construct(private Access $access) {}

    public static function today(Branch $branch): string
    {
        return CarbonImmutable::now($branch->timezone ?: config('rms.default_timezone', 'Asia/Colombo'))->toDateString();
    }

    public static function isDayClosed(string $branchId, string $date): bool
    {
        return FinanceDayClose::query()->where('branch_id', $branchId)->where('business_date', $date)->whereNull('reopened_at')->exists();
    }

    public static function isMonthClosed(string $businessId, string $date): bool
    {
        return FinanceMonthClose::query()->where('business_id', $businessId)->where('month', CarbonImmutable::parse($date)->startOfMonth()->toDateString())
            ->whereNull('reopened_at')->exists();
    }

    /** Decision 14: nothing is posted into, or edited in, a closed day or month. */
    public static function assertOpen(Branch $branch, string $date): void
    {
        if (self::isMonthClosed($branch->business_id, $date) || self::isDayClosed($branch->id, $date)) {
            throw new RuleViolation('period_closed', "Business day {$date} is closed for this branch.", 409, ['business_date' => $date]);
        }
    }

    /** Serialises petty cash writers for a branch, then returns the balance. */
    public static function lockPettyCash(Branch $branch): BigDecimal
    {
        Branch::query()->whereKey($branch->id)->lockForUpdate()->first();

        return Money::of(PettyCashMovement::query()->where('branch_id', $branch->id)->sum('amount'));
    }

    public static function pettyCashBalance(string $branchId): BigDecimal
    {
        return Money::of(PettyCashMovement::query()->where('branch_id', $branchId)->sum('amount'));
    }

    /** Caller holds lockPettyCash. $amount is signed. */
    public static function pettyMove(Branch $branch, string $date, string $type, BigDecimal $amount, string $reason, string $userId, ?string $expenseId = null): PettyCashMovement
    {
        $after = self::pettyCashBalance($branch->id)->plus($amount);
        if ($after->isNegative()) {
            throw new RuleViolation('petty_cash_insufficient', 'Not enough petty cash at this branch.', 409, ['balance' => Money::str($after->minus($amount))]);
        }

        return PettyCashMovement::create(['business_id' => $branch->business_id, 'branch_id' => $branch->id, 'business_date' => $date, 'type' => $type,
            'amount' => Money::str($amount), 'balance_after' => Money::str($after), 'expense_id' => $expenseId, 'reason' => $reason, 'created_by' => $userId]);
    }

    /**
     * Multi-branch period scope: from/to (Y-m-d, max 366 days, default last 7 days), branch_ids[] (default all permitted),
     * format=csv needs finance.export at every branch.
     *
     * @return array{from: string, to: string, branch_ids: list<string>, csv: bool}
     */
    public function scope(Request $request, string $permission = 'finance.view'): array
    {
        $data = $request->validate(['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'],
            'branch_ids' => ['nullable', 'array', 'max:100'], 'branch_ids.*' => ['uuid'], 'format' => ['nullable', 'in:json,csv']]);
        $user = $request->user();
        $permitted = $this->access->branchIds($user, $permission);
        $ids = array_values(array_unique($data['branch_ids'] ?? $permitted));
        if ($ids === [] || array_diff($ids, $permitted)) {
            throw new AuthorizationException;
        }
        $csv = ($data['format'] ?? 'json') === 'csv';
        if ($csv && array_diff($ids, $this->access->branchIds($user, 'finance.export'))) {
            throw new AuthorizationException;
        }
        $to = CarbonImmutable::parse($data['to'] ?? CarbonImmutable::now(config('rms.default_timezone', 'Asia/Colombo'))->toDateString());
        $from = isset($data['from']) ? CarbonImmutable::parse($data['from']) : $to->subDays(6);
        if ($from->gt($to)) {
            throw ValidationException::withMessages(['from' => 'The start date must be on or before the end date.']);
        }
        if ($from->diffInDays($to) > 365) {
            throw new RuleViolation('range_too_large', 'At most 366 days.', 422);
        }

        return ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'branch_ids' => $ids, 'csv' => $csv];
    }

    /**
     * Decision 10. Expected per method = completed payments − refunds by local date at the branch. Cash counted comes from cash-up:
     * expected + variance of the shifts opened that day (null while any of them is open). Card counted is the entered settlement.
     *
     * @return list<array<string, mixed>>
     */
    public function reconciliation(Branch $branch, string $date): array
    {
        $range = ReportQueries::rangeArgs($date, $date);
        $pay = collect(ReportQueries::select("SELECT p.method, sum(p.amount) AS total FROM payments p JOIN branches br ON br.id = p.branch_id
            WHERE p.status = 'completed' AND p.branch_id = ? AND ".ReportQueries::localRange('p.received_at').' GROUP BY 1', [$branch->id, ...$range]))->pluck('total', 'method');
        $ref = collect(ReportQueries::select('SELECT r.method, sum(r.amount) AS total FROM refunds r JOIN branches br ON br.id = r.branch_id
            WHERE r.branch_id = ? AND '.ReportQueries::localRange('r.refunded_at').' GROUP BY 1', [$branch->id, ...$range]))->pluck('total', 'method');
        $shifts = ReportQueries::select('SELECT count(*) FILTER (WHERE s.status = \'open\') AS open, coalesce(sum(s.variance), 0) AS variance
            FROM shifts s JOIN branches br ON br.id = s.branch_id WHERE s.branch_id = ? AND '.ReportQueries::localRange('s.opened_at'), [$branch->id, ...$range])[0];
        $stored = PaymentReconciliation::query()->where('branch_id', $branch->id)->where('business_date', $date)->get()->keyBy('method');

        return array_map(function (string $m) use ($pay, $ref, $shifts, $stored) {
            $expected = Money::of($pay[$m] ?? '0')->minus(Money::of($ref[$m] ?? '0'));
            $s = $stored[$m] ?? null;
            $counted = $m === 'cash'
                ? ((int) $shifts->open > 0 ? null : $expected->plus(Money::of($shifts->variance)))
                : ($s ? Money::of($s->counted) : null);
            $reconciled = $s?->status === 'reconciled';

            return ['method' => $m, 'expected' => Money::str($reconciled ? $s->expected : $expected), 'live_expected' => Money::str($expected),
                'counted' => $reconciled ? Money::str($s->counted) : ($counted ? Money::str($counted) : null),
                'variance' => $reconciled ? Money::str($s->variance) : ($counted ? Money::str($counted->minus($expected)) : null),
                'status' => $s->status ?? 'open', 'note' => $s?->note, 'reconciled_by' => $s?->reconciled_by, 'reconciled_at' => $s?->reconciled_at?->toIso8601String(),
                'open_shifts' => $m === 'cash' ? (int) $shifts->open : null];
        }, self::METHODS);
    }

    /**
     * Decision 12: from stored bill_taxes, never recomputed. Sales by orders.business_date of paid orders; refunds netted by refund local
     * date, pro rata to the refunded share of the bill.
     *
     * @return list<array<string, string|bool>>
     */
    public function taxSummary(array $branchIds, string $from, string $to): array
    {
        $in = ReportQueries::in($branchIds);
        $key = fn ($r) => "{$r->tax_name}|{$r->tax_type}|{$r->rate}|".($r->is_inclusive ? 1 : 0);
        $rows = [];
        foreach (ReportQueries::select("SELECT bt.tax_name, bt.tax_type, bt.rate, bt.is_inclusive, sum(bt.taxable_amount) AS base, sum(bt.tax_amount) AS tax
            FROM bill_taxes bt JOIN bills b ON b.id = bt.bill_id AND b.status <> 'void' JOIN orders o ON o.id = b.order_id
            WHERE o.branch_id IN {$in} AND o.business_date BETWEEN ? AND ? AND ".ReportQueries::PAID.' GROUP BY 1, 2, 3, 4', [...$branchIds, $from, $to]) as $r) {
            $rows[$key($r)] = ['r' => $r, 'base' => Money::of($r->base), 'tax' => Money::of($r->tax), 'rbase' => Money::of('0'), 'rtax' => Money::of('0')];
        }
        foreach (ReportQueries::select("SELECT bt.tax_name, bt.tax_type, bt.rate, bt.is_inclusive,
                sum(bt.taxable_amount * rf.amount / nullif(b.grand_total, 0)) AS base, sum(bt.tax_amount * rf.amount / nullif(b.grand_total, 0)) AS tax
            FROM (SELECT r.bill_id, sum(r.amount) AS amount FROM refunds r JOIN branches br ON br.id = r.branch_id
                  WHERE r.branch_id IN {$in} AND ".ReportQueries::localRange('r.refunded_at').' GROUP BY 1) rf
            JOIN bills b ON b.id = rf.bill_id JOIN bill_taxes bt ON bt.bill_id = b.id GROUP BY 1, 2, 3, 4', [...$branchIds, ...ReportQueries::rangeArgs($from, $to)]) as $r) {
            $rows[$key($r)] ??= ['r' => $r, 'base' => Money::of('0'), 'tax' => Money::of('0'), 'rbase' => Money::of('0'), 'rtax' => Money::of('0')];
            $rows[$key($r)]['rbase'] = Money::round(Money::of($r->base ?? '0'));
            $rows[$key($r)]['rtax'] = Money::round(Money::of($r->tax ?? '0'));
        }
        $out = array_map(fn ($x) => ['tax_name' => $x['r']->tax_name, 'tax_type' => $x['r']->tax_type, 'rate' => (string) $x['r']->rate,
            'inclusive' => (bool) $x['r']->is_inclusive, 'taxable_base' => Money::str($x['base']), 'tax' => Money::str($x['tax']),
            'refunded_base' => Money::str($x['rbase']), 'refunded_tax' => Money::str($x['rtax']),
            'net_base' => Money::str($x['base']->minus($x['rbase'])), 'net_tax' => Money::str($x['tax']->minus($x['rtax']))], array_values($rows));
        usort($out, fn ($a, $b) => [$a['tax_type'], $a['tax_name'], $a['rate']] <=> [$b['tax_type'], $b['tax_name'], $b['rate']]);

        return $out;
    }

    /**
     * Decision 13: balanced journal for one branch and business day. Sales side from paid orders of that business_date
     * (bill lines by category, discounts, taxes, service charge, delivery, payments received for those bills); refunds and
     * petty cash by local date; approved, non-void expenses by business_date. Any residual up to rms.finance.rounding_tolerance
     * goes to `rounding`; more is `export_unbalanced`.
     *
     * @return array{lines: list<array<string, string>>, unmapped: list<string>}
     */
    public function journal(Branch $branch, string $date): array
    {
        $b = $branch->id;
        $paidOrders = 'SELECT o.id FROM orders o WHERE o.branch_id = ? AND o.business_date = ? AND '.str_replace('o.status', 'o.status', ReportQueries::PAID);
        $lines = [];
        $add = function (string $key, string $desc, BigDecimal $debit, BigDecimal $credit) use (&$lines) {
            if ($debit->isZero() && $credit->isZero()) {
                return;
            }
            $net = $debit->minus($credit);
            $lines[] = ['key' => $key, 'description' => $desc, 'debit' => $net->isPositive() ? $net : Money::of('0'), 'credit' => $net->isNegative() ? $net->negated() : Money::of('0')];
        };

        foreach (ReportQueries::select("SELECT mi.category_id, mc.name, sum(bl.net_amount + bl.discount_amount) AS gross, sum(bl.discount_amount) AS discount
            FROM bill_lines bl JOIN bills b ON b.id = bl.bill_id AND b.status <> 'void' JOIN order_lines ol ON ol.id = bl.order_line_id
            JOIN menu_items mi ON mi.id = ol.menu_item_id LEFT JOIN menu_categories mc ON mc.id = mi.category_id
            WHERE b.order_id IN ({$paidOrders}) GROUP BY 1, 2", [$b, $date]) as $r) {
            $add($r->category_id ? "sales:category:{$r->category_id}" : 'sales:uncategorised', 'Sales '.($r->name ?? 'uncategorised'), Money::of('0'), Money::of($r->gross));
            $add('discount', 'Discounts '.($r->name ?? ''), Money::of($r->discount), Money::of('0'));
        }
        foreach (ReportQueries::select("SELECT bt.tax_name, bt.tax_type, bt.is_inclusive, sum(bt.tax_amount) AS tax
            FROM bill_taxes bt JOIN bills b ON b.id = bt.bill_id AND b.status <> 'void' WHERE b.order_id IN ({$paidOrders}) GROUP BY 1, 2, 3", [$b, $date]) as $r) {
            $tax = Money::of($r->tax);
            $key = $r->tax_type === 'service_charge' ? 'service_charge' : 'tax:'.$r->tax_name;
            $add($key, ($r->tax_type === 'service_charge' ? 'Service charge ' : 'Tax ').$r->tax_name, Money::of('0'), $tax);
            if ($r->is_inclusive) { // already inside line sales: move it out of sales
                $add('sales:inclusive_tax', 'Inclusive '.$r->tax_name.' within sales', $tax, Money::of('0'));
            }
        }
        $fees = ReportQueries::select("SELECT coalesce(sum(b.delivery_fee), 0) AS fee FROM bills b WHERE b.status <> 'void' AND b.order_id IN ({$paidOrders})", [$b, $date])[0];
        $add('delivery', 'Delivery fees', Money::of('0'), Money::of($fees->fee));
        foreach (ReportQueries::select("SELECT p.method, sum(p.amount) AS total FROM payments p JOIN bills b ON b.id = p.bill_id AND b.status <> 'void'
            WHERE p.status = 'completed' AND b.order_id IN ({$paidOrders}) GROUP BY 1", [$b, $date]) as $r) {
            $add("payment:{$r->method}", 'Payments '.$r->method, Money::of($r->total), Money::of('0'));
        }
        $sales = Money::sum(array_map(fn ($l) => $l['debit']->minus($l['credit']), $lines));
        $tolerance = Money::of((string) config('rms.finance.rounding_tolerance'));
        if ($sales->abs()->isGreaterThan($tolerance)) {
            throw new RuleViolation('export_unbalanced', 'Sales and payments for this day do not balance.', 422, ['difference' => Money::str($sales)]);
        }
        $add('rounding', 'Rounding', $sales->isNegative() ? $sales->negated() : Money::of('0'), $sales->isPositive() ? $sales : Money::of('0'));

        $range = ReportQueries::rangeArgs($date, $date);
        foreach (ReportQueries::select('SELECT r.method, sum(r.amount) AS total FROM refunds r JOIN branches br ON br.id = r.branch_id
            WHERE r.branch_id = ? AND '.ReportQueries::localRange('r.refunded_at').' GROUP BY 1', [$b, ...$range]) as $r) {
            $add('refunds', 'Refunds '.$r->method, Money::of($r->total), Money::of('0'));
            $add("payment:{$r->method}", 'Refunds paid '.$r->method, Money::of('0'), Money::of($r->total));
        }
        foreach (Expense::query()->where('branch_id', $b)->where('business_date', $date)->where('status', 'approved')
            ->selectRaw('category_id, payment_source, sum(amount) AS total')->groupBy('category_id', 'payment_source')->get() as $e) {
            $add("expense:category:{$e->category_id}", 'Expenses', Money::of($e->total), Money::of('0'));
            $add($e->payment_source === 'drawer' ? 'payment:cash' : 'source:'.$e->payment_source, 'Expenses paid by '.$e->payment_source, Money::of('0'), Money::of($e->total));
        }
        $topUps = Money::of(PettyCashMovement::query()->where('branch_id', $b)->where('business_date', $date)->whereIn('type', ['top_up', 'adjust'])->sum('amount'));
        $add('source:petty_cash', 'Petty cash top-ups', $topUps, Money::of('0'));
        $add('source:bank', 'Petty cash top-ups', Money::of('0'), $topUps);

        // Merge by key, then check the books balance exactly.
        $merged = [];
        foreach ($lines as $l) {
            $m = $merged[$l['key']] ?? ['key' => $l['key'], 'description' => $l['description'], 'net' => Money::of('0')];
            $m['net'] = $m['net']->plus($l['debit'])->minus($l['credit']);
            $merged[$l['key']] = $m;
        }
        $codes = AccountMapping::query()->where('business_id', $branch->business_id)->pluck('account_code', 'mapping_key');
        $out = [];
        $dr = Money::of('0');
        $cr = Money::of('0');
        foreach ($merged as $m) {
            if ($m['net']->isZero()) {
                continue;
            }
            $d = $m['net']->isPositive() ? $m['net'] : Money::of('0');
            $c = $m['net']->isNegative() ? $m['net']->negated() : Money::of('0');
            [$dr, $cr] = [$dr->plus($d), $cr->plus($c)];
            $out[] = ['date' => $date, 'branch' => $branch->name, 'mapping_key' => $m['key'], 'account_code' => (string) ($codes[$m['key']] ?? ''),
                'description' => $m['description'], 'debit' => Money::str($d), 'credit' => Money::str($c)];
        }
        if (! $dr->isEqualTo($cr)) {
            throw new RuleViolation('export_unbalanced', 'The journal does not balance.', 422, ['debit' => Money::str($dr), 'credit' => Money::str($cr)]);
        }

        return ['lines' => $out, 'unmapped' => array_values(array_unique(array_column(array_filter($out, fn ($l) => $l['account_code'] === ''), 'mapping_key')))];
    }

    /** Business scope from grants (tenant-wide = all businesses). @return list<string> */
    public function businessIds(User $user, string $permission): array
    {
        $grants = $this->access->grants($user)->where('permission_code', $permission);
        $q = DB::connection('tenant')->table('businesses')->orderBy('created_at');

        return ($grants->contains(fn ($g) => $g->business_id === null) ? $q : $q->whereIn('id', $grants->pluck('business_id')->unique()->all()))->pluck('id')->all();
    }

    public function business(User $user, string $permission, ?string $businessId): string
    {
        $ids = $this->businessIds($user, $permission);
        if ($businessId !== null ? ! in_array($businessId, $ids, true) : $ids === []) {
            throw new AuthorizationException;
        }

        return $businessId ?? $ids[0];
    }
}
