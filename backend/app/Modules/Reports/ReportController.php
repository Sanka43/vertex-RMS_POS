<?php

namespace App\Modules\Reports;

use App\Core\Authorization\Access;
use App\Core\Http\ApiResponse;
use App\Core\Http\RuleViolation;
use App\Core\Licensing\Entitlements;
use App\Core\Tenant\TenantManager;
use App\Modules\Business\Branch;
use App\Modules\Inventory\InventoryService;
use App\Modules\Pos\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Read-only reports (spec §6.18 limited by §17.1, docs/m8-spec.md "Reports"). All amounts are LKR decimal strings;
 * every response carries meta.definition and meta.timezone. Rows above 5 000 are refused with range_too_large.
 */
class ReportController
{
    public const MAX_ROWS = 5000;

    private const MONEY = ['gross', 'discounts', 'promotions', 'net_sales', 'service_charge', 'tax_exclusive', 'tax_inclusive', 'total_billed', 'refunds'];

    public function __construct(private Access $access) {}

    // ---- helpers ----

    /** @param list<array<string, mixed>> $rows */
    private function respond(ReportScope $scope, string $name, string $definition, array $rows, array $extra = []): Response
    {
        if (count($rows) > self::MAX_ROWS) {
            throw new RuleViolation('range_too_large', 'Too many rows; narrow the dates or branches.', 422);
        }
        if ($scope->csv) {
            $names = $this->branchNames($scope->branchIds);

            return Csv::download("{$name}_{$scope->from}_{$scope->to}.csv",
                ['branches' => array_map(fn ($id) => $names[$id], $scope->branchIds)] + $scope->filters, $rows);
        }

        return ApiResponse::ok(['rows' => $rows] + $extra, 'OK', 200,
            ['definition' => $definition, 'timezone' => $scope->timezone(), 'filters' => $scope->filters]);
    }

    private function branchNames(array $ids): array
    {
        return Branch::query()->whereIn('id', $ids)->pluck('name', 'id')->all();
    }

    private static function money(object|array $row, array $keys): array
    {
        $row = (array) $row;
        foreach ($keys as $k) {
            $row[$k] = Money::str($row[$k] ?? '0');
        }

        return $row;
    }

    private static function avg(string $total, int $count): string
    {
        return $count > 0 ? (string) BigDecimal::of($total)->dividedBy($count, 2, RoundingMode::HalfUp) : '0.00';
    }

    private static function qty(mixed $v): string
    {
        return (string) BigDecimal::of((string) ($v ?? '0'))->toScale(3, RoundingMode::HalfUp);
    }

    private static function periodSql(string $group, string $col): string
    {
        return $group === 'day' ? $col : "date_trunc('{$group}', {$col})::date";
    }

    // ---- reports ----

    public function salesSummary(Request $request): Response
    {
        $scope = ReportScope::from($request, $this->access);
        $group = $request->validate(['group' => ['nullable', 'in:day,week,month']])['group'] ?? 'day';
        $names = $this->branchNames($scope->branchIds);

        $rows = [];
        $blank = array_fill_keys(self::MONEY, '0') + ['orders' => 0, 'refund_count' => 0];
        foreach (ReportQueries::sales($scope->branchIds, $scope->from, $scope->to, self::periodSql($group, 'o.business_date')) as $r) {
            $rows["{$r->period}|{$r->branch_id}"] = array_merge($blank, (array) $r);
        }
        foreach (ReportQueries::refunds($scope->branchIds, $scope->from, $scope->to, self::periodSql($group, 'd')) as $r) {
            $key = "{$r->period}|{$r->branch_id}";
            $rows[$key] = array_merge($rows[$key] ?? $blank + ['period' => $r->period, 'branch_id' => $r->branch_id],
                ['refunds' => $r->refunds, 'refund_count' => $r->refund_count]);
        }
        ksort($rows);

        $totals = $blank;
        $out = [];
        foreach ($rows as $r) {
            foreach (self::MONEY as $k) {
                $totals[$k] = (string) Money::of($totals[$k])->plus(Money::of($r[$k]));
            }
            $totals['orders'] += (int) $r['orders'];
            $totals['refund_count'] += (int) $r['refund_count'];
            $out[] = $this->summaryRow($r + ['branch_name' => $names[$r['branch_id']] ?? null]);
        }
        $totals = $this->summaryRow(['period' => 'total', 'branch_id' => null, 'branch_name' => 'All'] + $totals);

        return $this->respond($scope, 'sales-summary', 'Sales by business date of paid orders (non-void bills). Gross = menu price before discounts incl. inclusive tax; discounts include promotions (also shown alone as promotions); '
            .'net sales = gross − discounts − inclusive tax; total billed = gross − discounts + service charge + exclusive tax. Refunds by refund date. '
            .'Net after refunds = total billed − refunds.', $scope->csv ? [...$out, $totals] : $out, ['totals' => $totals, 'group' => $group]);
    }

    private function summaryRow(array $r): array
    {
        $r = self::money($r, self::MONEY);

        return ['period' => (string) $r['period'], 'branch_id' => $r['branch_id'], 'branch_name' => $r['branch_name'], 'orders' => (int) $r['orders'],
            'gross' => $r['gross'], 'discounts' => $r['discounts'], 'promotions' => $r['promotions'], 'net_sales' => $r['net_sales'], 'service_charge' => $r['service_charge'],
            'tax_exclusive' => $r['tax_exclusive'], 'tax_inclusive' => $r['tax_inclusive'], 'total_billed' => $r['total_billed'],
            'refund_count' => (int) $r['refund_count'], 'refunds' => $r['refunds'],
            'net_after_refunds' => Money::str(Money::of($r['total_billed'])->minus(Money::of($r['refunds']))),
            'average_bill' => self::avg($r['total_billed'], (int) $r['orders'])];
    }

    public function salesByItem(Request $request): Response
    {
        $scope = ReportScope::from($request, $this->access);
        $data = $request->validate(['sort' => ['nullable', 'in:quantity,net,name'], 'top' => ['nullable', 'integer', 'between:1,500']]);
        $rows = array_map(fn ($r) => ['menu_item_id' => $r->menu_item_id, 'item_variant_id' => $r->item_variant_id, 'item_name' => $r->item_name,
            'variant_name' => $r->variant_name, 'category_name' => $r->category_name, 'quantity' => self::qty($r->quantity),
            'void_quantity' => self::qty($r->void_quantity)] + self::money($r, ['gross', 'discounts', 'net', 'total']),
            ReportQueries::items($scope->branchIds, $scope->from, $scope->to));
        $rows = array_map(fn ($r) => array_intersect_key($r, array_flip(['menu_item_id', 'item_variant_id', 'item_name', 'variant_name', 'category_name',
            'quantity', 'void_quantity', 'gross', 'discounts', 'net', 'total'])), $rows);
        $sort = $data['sort'] ?? 'net';
        usort($rows, fn ($a, $b) => $sort === 'name' ? [$a['item_name'], $a['variant_name']] <=> [$b['item_name'], $b['variant_name']]
            : (BigDecimal::of($b[$sort])->compareTo($a[$sort]) ?: strcmp($a['item_name'], $b['item_name'])));
        if ($data['top'] ?? null) {
            $rows = array_slice($rows, 0, $data['top']);
        }

        return $this->respond($scope, 'sales-by-item', 'Order lines of paid orders by business date. Gross/discounts/net/total are the amounts allocated to the line on its non-void bill; '
            .'void quantity counts voided lines.', $rows);
    }

    public function salesByCategory(Request $request): Response
    {
        $scope = ReportScope::from($request, $this->access);
        $rows = array_map(fn ($r) => ['category_id' => $r->category_id, 'category_name' => $r->category_name, 'quantity' => self::qty($r->quantity),
            'void_quantity' => self::qty($r->void_quantity), 'gross' => Money::str($r->gross), 'discounts' => Money::str($r->discounts),
            'net' => Money::str($r->net), 'total' => Money::str($r->total)],
            ReportQueries::items($scope->branchIds, $scope->from, $scope->to, 'category'));
        usort($rows, fn ($a, $b) => BigDecimal::of($b['net'])->compareTo($a['net']) ?: strcmp($a['category_name'], $b['category_name']));

        return $this->respond($scope, 'sales-by-category', 'Sales by item rolled up to the menu category.', $rows);
    }

    public function salesByHour(Request $request): Response
    {
        $scope = ReportScope::from($request, $this->access);
        $rows = ReportQueries::select("
            SELECT extract(isodow FROM o.business_date)::int AS weekday,
                   extract(hour FROM (coalesce(o.closed_at, o.opened_at) AT TIME ZONE br.timezone))::int AS hour,
                   count(DISTINCT o.id) AS orders, sum(b.grand_total) AS total_billed
            FROM orders o JOIN branches br ON br.id = o.branch_id
            JOIN bills b ON b.order_id = o.id AND b.status <> 'void'
            WHERE o.branch_id IN ".ReportQueries::in($scope->branchIds).' AND o.business_date BETWEEN ? AND ? AND '.ReportQueries::PAID.'
            GROUP BY 1, 2 ORDER BY 1, 2', [...$scope->branchIds, $scope->from, $scope->to]);

        return $this->respond($scope, 'sales-by-hour', 'Paid orders per weekday (1 = Monday) and hour the order closed, in the branch timezone.',
            array_map(fn ($r) => ['weekday' => (int) $r->weekday, 'hour' => (int) $r->hour, 'orders' => (int) $r->orders, 'total_billed' => Money::str($r->total_billed)], $rows));
    }

    public function payments(Request $request): Response
    {
        $scope = ReportScope::from($request, $this->access);
        $names = $this->branchNames($scope->branchIds);
        $rows = array_map(fn ($r) => ['date' => $r->period, 'branch_id' => $r->branch_id, 'branch_name' => $names[$r->branch_id] ?? null, 'method' => $r->method,
            'payment_count' => (int) $r->payment_count, 'amount' => Money::str($r->amount)],
            ReportQueries::payments($scope->branchIds, $scope->from, $scope->to));
        usort($rows, fn ($a, $b) => [$a['date'], $a['branch_name'], $a['method']] <=> [$b['date'], $b['branch_name'], $b['method']]);

        $byMethod = [];
        foreach ($rows as $r) {
            $byMethod[$r['method']] = Money::of($byMethod[$r['method']] ?? '0')->plus(Money::of($r['amount']));
        }
        $paid = Money::sum($byMethod);
        $refunds = Money::sum(array_map(fn ($r) => $r->refunds, ReportQueries::refunds($scope->branchIds, $scope->from, $scope->to)));
        $voided = ReportQueries::select('
            SELECT p.id, p.branch_id, p.method, p.amount, p.void_reason, p.voided_at, p.voided_by, u.name AS voided_by_name, o.order_number
            FROM payments p JOIN branches br ON br.id = p.branch_id JOIN orders o ON o.id = p.order_id LEFT JOIN users u ON u.id = p.voided_by
            WHERE p.status = \'void\' AND p.branch_id IN '.ReportQueries::in($scope->branchIds).' AND '.ReportQueries::localRange('p.voided_at').'
            ORDER BY p.voided_at', [...$scope->branchIds, ...ReportQueries::rangeArgs($scope->from, $scope->to)]);

        return $this->respond($scope, 'payments', 'Completed payments by the local date received (amount applied to the bill; cash change excluded). '
            .'Net collected = payments − refunds (by refund date). Voided payments are listed separately.', $rows, [
                'totals' => ['by_method' => array_map(fn ($v) => Money::str($v), $byMethod), 'payments' => Money::str($paid),
                    'refunds' => Money::str($refunds), 'net_collected' => Money::str($paid->minus($refunds))],
                'voided' => array_map(fn ($v) => ['id' => $v->id, 'branch_id' => $v->branch_id, 'order_number' => $v->order_number, 'method' => $v->method,
                    'amount' => Money::str($v->amount), 'reason' => $v->void_reason, 'voided_by' => $v->voided_by, 'voided_by_name' => $v->voided_by_name,
                    'voided_at' => $v->voided_at], $voided),
            ]);
    }

    public function tax(Request $request): Response
    {
        $scope = ReportScope::from($request, $this->access);
        $group = $request->validate(['group' => ['nullable', 'in:day,month']])['group'] ?? 'day';
        $rows = ReportQueries::select('
            SELECT '.self::periodSql($group, 'o.business_date').' AS period, bt.tax_name, bt.rate, bt.is_inclusive,
                   sum(bt.taxable_amount) AS taxable_amount, sum(bt.tax_amount) AS tax_amount
            FROM orders o JOIN bills b ON b.order_id = o.id AND b.status <> \'void\' JOIN bill_taxes bt ON bt.bill_id = b.id
            WHERE bt.tax_type = \'tax\' AND o.branch_id IN '.ReportQueries::in($scope->branchIds).' AND o.business_date BETWEEN ? AND ? AND '.ReportQueries::PAID.'
            GROUP BY 1, 2, 3, 4 ORDER BY 1, 2, 3', [...$scope->branchIds, $scope->from, $scope->to]);

        return $this->respond($scope, 'tax', 'Tax per profile on bills of paid orders by business date (exclusive and inclusive shown separately). '
            .'Operational report, not a VAT/SSCL return (decision 17).',
            array_map(fn ($r) => ['period' => (string) $r->period, 'tax_name' => $r->tax_name, 'rate' => (string) BigDecimal::of($r->rate)->strippedOfTrailingZeros(),
                'is_inclusive' => (bool) $r->is_inclusive, 'taxable_amount' => Money::str($r->taxable_amount), 'tax_amount' => Money::str($r->tax_amount)], $rows),
            ['group' => $group]);
    }

    public function voidsRefunds(Request $request): Response
    {
        $scope = ReportScope::from($request, $this->access);
        $user = $request->validate(['user_id' => ['nullable', 'uuid']])['user_id'] ?? null;
        $in = ReportQueries::in($scope->branchIds);
        $range = fn (string $col) => [...$scope->branchIds, ...ReportQueries::rangeArgs($scope->from, $scope->to), ...($user ? [$user] : [])];
        $by = fn (string $col) => $user ? " AND {$col} = ?" : '';

        $sections = [
            'voided_lines' => ['ol.voided_at', 'ol.voided_by', "SELECT 'voided_line' AS section, ol.voided_at AS at, br.timezone, o.order_number, ol.item_name || ' (' || ol.variant_name || ')' AS description,
                ol.quantity, ol.line_subtotal AS amount, ol.void_reason AS reason, ol.voided_by AS user_id, NULL::text AS method, NULL::boolean AS restocked
                FROM order_lines ol JOIN orders o ON o.id = ol.order_id JOIN branches br ON br.id = o.branch_id WHERE ol.voided_at IS NOT NULL AND o.branch_id IN {$in}"],
            'voided_payments' => ['p.voided_at', 'p.voided_by', "SELECT 'voided_payment' AS section, p.voided_at AS at, br.timezone, o.order_number, 'Payment' AS description, NULL::numeric AS quantity, p.amount AS amount, p.void_reason AS reason, p.voided_by AS user_id, p.method AS method, NULL::boolean AS restocked
                FROM payments p JOIN orders o ON o.id = p.order_id JOIN branches br ON br.id = p.branch_id WHERE p.status = 'void' AND p.branch_id IN {$in}"],
            'voided_bills' => ['b.voided_at', 'b.voided_by', "SELECT 'voided_bill' AS section, b.voided_at AS at, br.timezone, o.order_number, 'Bill ' || b.bill_number AS description, NULL::numeric AS quantity, b.grand_total AS amount, b.void_reason AS reason, b.voided_by AS user_id, NULL::text AS method, NULL::boolean AS restocked
                FROM bills b JOIN orders o ON o.id = b.order_id JOIN branches br ON br.id = b.branch_id WHERE b.status = 'void' AND b.branch_id IN {$in}"],
            'cancelled_orders' => ['o.cancelled_at', 'o.cancelled_by', "SELECT 'cancelled_order' AS section, o.cancelled_at AS at, br.timezone, o.order_number, 'Order' AS description, NULL::numeric AS quantity, o.grand_total AS amount, o.cancel_reason AS reason, o.cancelled_by AS user_id, NULL::text AS method, NULL::boolean AS restocked
                FROM orders o JOIN branches br ON br.id = o.branch_id WHERE o.status = 'cancelled' AND o.branch_id IN {$in}"],
            'refunds' => ['r.refunded_at', 'r.refunded_by', "SELECT 'refund' AS section, r.refunded_at AS at, br.timezone, o.order_number, 'Refund' AS description, NULL::numeric AS quantity, r.amount, r.reason, r.refunded_by AS user_id, r.method,
                EXISTS (SELECT 1 FROM stock_movements sm WHERE sm.movement_type = 'sale_reversal' AND sm.reference_type = 'refund' AND sm.reference_id = r.id) AS restocked
                FROM refunds r JOIN orders o ON o.id = r.order_id JOIN branches br ON br.id = r.branch_id WHERE r.branch_id IN {$in}"],
        ];
        $rows = [];
        foreach ($sections as [$col, $userCol, $sql]) {
            foreach (ReportQueries::select($sql.' AND '.ReportQueries::localRange($col).$by($userCol), $range($col)) as $r) {
                $rows[] = $r;
            }
        }
        $users = DB::connection('tenant')->table('users')->whereIn('id', array_filter(array_unique(array_column($rows, 'user_id'))))->pluck('name', 'id');
        usort($rows, fn ($a, $b) => [$a->section, $a->at] <=> [$b->section, $b->at]);
        // The screen formats the time itself; a spreadsheet cannot, so the CSV has the branch's local time with its offset.
        $at = fn ($r) => $scope->csv ? CarbonImmutable::parse($r->at)->setTimezone($r->timezone)->format('Y-m-d H:i P') : $r->at;
        $rows = array_map(fn ($r) => ['section' => $r->section, 'at' => $at($r), 'order_number' => $r->order_number, 'description' => $r->description,
            'quantity' => $r->quantity === null ? null : self::qty($r->quantity), 'amount' => Money::str($r->amount), 'reason' => $r->reason,
            'user_id' => $r->user_id, 'user_name' => $users[$r->user_id] ?? null, 'method' => $r->method,
            'restocked' => $r->restocked === null ? null : (bool) $r->restocked], $rows);

        return $this->respond($scope, 'voids-refunds', 'Voided lines, voided payments and bills, cancelled orders and refunds by the local date they happened. '
            .'Restocked = the refund put stock back (a sale_reversal stock movement for that refund).', $rows);
    }

    public function cashiers(Request $request): Response
    {
        $scope = ReportScope::from($request, $this->access);
        $in = ReportQueries::in($scope->branchIds);
        $b = $scope->branchIds;
        $rows = [];
        $put = function (array $found, array $fields) use (&$rows) {
            foreach ($found as $r) {
                $rows[$r->user_id] = array_merge($rows[$r->user_id] ?? ['user_id' => $r->user_id, 'orders' => 0, 'total_billed' => '0', 'discounts' => '0',
                    'void_lines' => 0, 'payments_taken' => '0', 'refund_count' => 0, 'refunds' => '0'], array_intersect_key((array) $r, array_flip($fields)));
            }
        };
        $put(ReportQueries::select("SELECT o.opened_by AS user_id, count(DISTINCT o.id) AS orders, sum(b.grand_total) AS total_billed, sum(b.discount_total) AS discounts
            FROM orders o JOIN bills b ON b.order_id = o.id AND b.status <> 'void' WHERE o.branch_id IN {$in} AND o.business_date BETWEEN ? AND ? AND ".ReportQueries::PAID.'
            GROUP BY 1', [...$b, $scope->from, $scope->to]), ['orders', 'total_billed', 'discounts']);
        $put(ReportQueries::select("SELECT ol.voided_by AS user_id, count(*) AS void_lines FROM order_lines ol JOIN orders o ON o.id = ol.order_id
            JOIN branches br ON br.id = o.branch_id WHERE ol.voided_at IS NOT NULL AND o.branch_id IN {$in} AND ".ReportQueries::localRange('ol.voided_at').'
            GROUP BY 1', [...$b, ...ReportQueries::rangeArgs($scope->from, $scope->to)]), ['void_lines']);
        $put(ReportQueries::select("SELECT p.received_by AS user_id, sum(p.amount) AS payments_taken FROM payments p JOIN branches br ON br.id = p.branch_id
            WHERE p.status = 'completed' AND p.branch_id IN {$in} AND ".ReportQueries::localRange('p.received_at').'
            GROUP BY 1', [...$b, ...ReportQueries::rangeArgs($scope->from, $scope->to)]), ['payments_taken']);
        $put(ReportQueries::select("SELECT r.refunded_by AS user_id, count(*) AS refund_count, sum(r.amount) AS refunds FROM refunds r JOIN branches br ON br.id = r.branch_id
            WHERE r.branch_id IN {$in} AND ".ReportQueries::localRange('r.refunded_at').'
            GROUP BY 1', [...$b, ...ReportQueries::rangeArgs($scope->from, $scope->to)]), ['refund_count', 'refunds']);
        $users = DB::connection('tenant')->table('users')->whereIn('id', array_keys($rows))->pluck('name', 'id');
        $out = array_values(array_map(fn ($r) => ['user_id' => $r['user_id'], 'user_name' => $users[$r['user_id']] ?? null, 'orders' => (int) $r['orders'],
            'void_lines' => (int) $r['void_lines'], 'refund_count' => (int) $r['refund_count']]
            + self::money($r, ['total_billed', 'discounts', 'payments_taken', 'refunds']), $rows));
        $out = array_map(fn ($r) => array_intersect_key($r, array_flip(['user_id', 'user_name', 'orders', 'total_billed', 'discounts', 'void_lines',
            'payments_taken', 'refund_count', 'refunds'])), $out);
        usort($out, fn ($a, $b) => strcmp((string) $a['user_name'], (string) $b['user_name']));

        return $this->respond($scope, 'cashiers', 'Per staff member: paid orders they opened (by business date) with total billed and discounts; '
            .'lines they voided, payments they took and refunds they made (by local date).', $out);
    }

    public function stock(Request $request, TenantManager $tenants, Entitlements $entitlements, InventoryService $inventory): Response
    {
        if (! $entitlements->allows($tenants->current(), 'inventory')) {
            return ApiResponse::error('module_not_licensed', 'Inventory is not included in your plan.', 403);
        }
        $scope = ReportScope::from($request, $this->access);
        $allowed = $this->access->branchIds($request->user(), 'inventory.view');
        if (array_diff($scope->branchIds, $allowed)) {
            throw new AuthorizationException;
        }
        $moves = collect(ReportQueries::select('
            SELECT sm.branch_id, sm.inventory_item_id, sm.movement_type, sum(sm.quantity) AS qty
            FROM stock_movements sm JOIN branches br ON br.id = sm.branch_id
            WHERE sm.branch_id IN '.ReportQueries::in($scope->branchIds).' AND '.ReportQueries::localRange('sm.created_at').'
            GROUP BY 1, 2, 3', [...$scope->branchIds, ...ReportQueries::rangeArgs($scope->from, $scope->to)]))
            ->groupBy(fn ($m) => "{$m->branch_id}|{$m->inventory_item_id}");

        $rows = [];
        $negative = 0;
        foreach (Branch::query()->whereIn('id', $scope->branchIds)->orderBy('name')->get() as $branch) {
            foreach ($inventory->stockQuery($branch)->orderBy('i.name')->get() as $i) {
                $m = ($moves["{$branch->id}|{$i->id}"] ?? collect())->pluck('qty', 'movement_type');
                $onHand = BigDecimal::of((string) $i->on_hand);
                $negative += $onHand->isNegative() ? 1 : 0;
                $rows[] = ['branch_id' => $branch->id, 'branch_name' => $branch->name, 'inventory_item_id' => $i->id, 'item_code' => $i->item_code,
                    'name' => $i->name, 'unit' => $i->unit, 'status' => $i->status, 'on_hand' => self::qty($i->on_hand), 'reorder_level' => self::qty($i->reorder_level),
                    'is_low' => (bool) $i->is_low, 'sale' => self::qty($m['sale'] ?? 0), 'sale_reversal' => self::qty($m['sale_reversal'] ?? 0),
                    'adjustment' => self::qty($m['adjustment'] ?? 0), 'opening' => self::qty($m['opening'] ?? 0)];
            }
        }

        return $this->respond($scope, 'stock', 'On hand now and threshold per branch (low = same rule as /stock/low); movements in the range by type '
            .'(signed base-unit quantities, local date). No valuation.', $rows, ['negative_count' => $negative]);
    }
}
