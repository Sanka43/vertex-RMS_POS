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
use App\Modules\Pos\PosService;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * M14a analytics (docs/m14-spec.md "a. Analytics"): sales by channel, peak hours, AOV trend, branch comparison,
 * consolidated dashboard and rule-based estimates. Counted orders and money definitions come from ReportQueries (decision 2);
 * dates are business dates, which are already local to each branch (decision 3). AOV = net sales ÷ paid orders.
 */
class AnalyticsController
{
    private const MONEY = ['gross', 'discounts', 'net', 'tax'];

    public function __construct(private Access $access) {}

    /** Accepts branch_id (one branch) as well as the M8 branch_ids[]. */
    private function scope(Request $request, string $permission = 'reports.view'): ReportScope
    {
        $one = $request->query('branch_id');
        if (is_string($one) && $one !== '') {
            $request->query->set('branch_ids', [$one]);
            $request->merge(['branch_ids' => [$one]]);
        }

        return ReportScope::from($request, $this->access, $permission);
    }

    private function channel(Request $request): ?string
    {
        $c = $request->query('channel');
        if ($c === null || $c === '') {
            return null;
        }
        if (! in_array($c, ReportQueries::CHANNELS, true)) {
            throw new RuleViolation('invalid_channel', 'Channel must be pos, qr, online or kiosk.', 422);
        }

        return $c;
    }

    private static function avg(mixed $total, int $count): ?string
    {
        return $count > 0 ? (string) Money::of($total ?? '0')->dividedBy($count, 2, RoundingMode::HalfUp) : null;
    }

    private static function pct(mixed $part, mixed $whole): ?string
    {
        $w = BigDecimal::of((string) ($whole ?? '0'));

        return $w->isZero() ? null : (string) BigDecimal::of((string) ($part ?? '0'))->multipliedBy(100)->dividedBy($w, 2, RoundingMode::HalfUp);
    }

    private function meta(ReportScope $scope, string $definition): array
    {
        return ['definition' => $definition, 'from' => $scope->from, 'to' => $scope->to, 'branch_ids' => $scope->branchIds,
            'timezone' => $scope->timezone(), 'timezones' => Branch::query()->whereIn('id', $scope->branchIds)->pluck('timezone', 'id')->all(),
            'filters' => $scope->filters];
    }

    private function respond(ReportScope $scope, string $name, string $definition, array $data, array $csvRows): Response
    {
        if ($scope->csv) {
            $names = Branch::query()->whereIn('id', $scope->branchIds)->pluck('name', 'id');

            return Csv::download("{$name}_{$scope->from}_{$scope->to}.csv",
                ['branches' => array_map(fn ($id) => $names[$id], $scope->branchIds)] + $scope->filters, $csvRows);
        }

        return ApiResponse::ok($data, 'OK', 200, $this->meta($scope, $definition));
    }

    // ---- reports ----

    public function salesByChannel(Request $request): Response
    {
        $scope = $this->scope($request);
        $series = $request->validate(['granularity' => ['nullable', 'in:day']])['granularity'] ?? null;
        [$ot, $args] = ReportQueries::orders($scope->branchIds, $scope->from, $scope->to);
        $found = collect(ReportQueries::select("SELECT channel, count(*) AS orders, sum(gross) AS gross, sum(discounts) AS discounts,
            sum(net) AS net, sum(tax) AS tax FROM {$ot} GROUP BY 1", $args))->keyBy('channel');

        $totals = array_fill_keys(self::MONEY, Money::of('0')) + ['orders' => 0];
        foreach ($found as $r) {
            foreach (self::MONEY as $k) {
                $totals[$k] = $totals[$k]->plus(Money::of($r->$k));
            }
            $totals['orders'] += (int) $r->orders;
        }
        $rows = [];
        foreach (ReportQueries::CHANNELS as $c) {
            $r = $found[$c] ?? null;
            $row = ['channel' => $c, 'orders' => (int) ($r->orders ?? 0)];
            foreach (self::MONEY as $k) {
                $row[$k] = Money::str($r->$k ?? '0');
            }
            $rows[] = $row + ['avg_order_value' => self::avg($row['net'], $row['orders']), 'share_pct' => self::pct($row['net'], $totals['net'])];
        }
        $totalRow = ['channel' => 'total', 'orders' => $totals['orders']] + array_map(fn ($v) => Money::str($v), array_intersect_key($totals, array_flip(self::MONEY)));
        $totalRow = ['channel' => 'total', 'orders' => $totals['orders'], 'gross' => $totalRow['gross'], 'discounts' => $totalRow['discounts'],
            'net' => $totalRow['net'], 'tax' => $totalRow['tax'], 'avg_order_value' => self::avg($totals['net'], $totals['orders']),
            'share_pct' => $totals['orders'] ? '100.00' : null];

        $data = ['rows' => $rows, 'totals' => $totalRow];
        if ($series) {
            $data['series'] = array_map(fn ($r) => ['date' => (string) $r->d, 'channel' => $r->channel, 'orders' => (int) $r->orders, 'net' => Money::str($r->net)],
                ReportQueries::select("SELECT d, channel, count(*) AS orders, sum(net) AS net FROM {$ot} GROUP BY 1, 2 ORDER BY 1, 2", $args));
        }

        return $this->respond($scope, 'sales-by-channel', 'Paid orders by business date split by channel (pos, qr, online, kiosk): the source of the order\'s first line, pos when unknown. '
            .'Net = gross − discounts − inclusive tax (same as sales summary net sales); tax = exclusive + inclusive tax; AOV = net ÷ orders; share = channel net ÷ total net.',
            $data, [...$rows, $totalRow]);
    }

    public function peakHours(Request $request): Response
    {
        $scope = $this->scope($request);
        $channel = $this->channel($request);
        [$ot, $args] = ReportQueries::orders($scope->branchIds, $scope->from, $scope->to, $channel);
        $found = collect(ReportQueries::select("SELECT weekday, hour, count(*) AS orders, sum(net) AS net FROM {$ot} GROUP BY 1, 2", $args))
            ->keyBy(fn ($r) => ($r->weekday - 1).'|'.$r->hour);
        $grid = [];
        $byDay = array_fill(0, 7, 0);
        for ($w = 0; $w < 7; $w++) {
            for ($h = 0; $h < 24; $h++) {
                $r = $found["{$w}|{$h}"] ?? null;
                $grid[] = ['weekday' => $w, 'hour' => $h, 'orders' => (int) ($r->orders ?? 0), 'net' => Money::str($r->net ?? '0')];
                $byDay[$w] += (int) ($r->orders ?? 0);
            }
        }
        $top = array_values(array_filter($grid, fn ($c) => $c['orders'] > 0));
        usort($top, fn ($a, $b) => [$b['orders'], $a['weekday'], $a['hour']] <=> [$a['orders'], $b['weekday'], $b['hour']]);
        $busiest = max($byDay) > 0 ? array_search(max($byDay), $byDay, true) : null;

        return $this->respond($scope, 'peak-hours', 'Paid orders per weekday of the business date (0 = Monday) and the local hour the order closed, in each branch\'s timezone. '
            .'Same orders as sales-by-hour; net as sales by channel.',
            ['grid' => $grid, 'top_hours' => array_slice($top, 0, 5), 'busiest_weekday' => $busiest, 'channel' => $channel], $grid);
    }

    /** Daily [date => [orders, net]] including empty days. */
    private function daily(array $branches, string $from, string $to): array
    {
        [$ot, $args] = ReportQueries::orders($branches, $from, $to);
        $found = collect(ReportQueries::select("SELECT d, count(*) AS orders, sum(net) AS net FROM {$ot} GROUP BY 1", $args))->keyBy(fn ($r) => (string) $r->d);
        $out = [];
        for ($d = CarbonImmutable::parse($from); $d->lte(CarbonImmutable::parse($to)); $d = $d->addDay()) {
            $r = $found[$d->toDateString()] ?? null;
            $out[$d->toDateString()] = ['orders' => (int) ($r->orders ?? 0), 'net' => Money::str($r->net ?? '0')];
        }

        return $out;
    }

    public function aovTrend(Request $request): Response
    {
        $scope = $this->scope($request);
        $g = $request->validate(['granularity' => ['nullable', 'in:day,week,month']])['granularity'] ?? 'day';
        $daily = $this->daily($scope->branchIds, $scope->from, $scope->to);
        $buckets = [];
        foreach ($daily as $date => $v) {
            $c = CarbonImmutable::parse($date);
            $key = match ($g) {
                'week' => $c->startOfWeek(CarbonImmutable::MONDAY)->toDateString(), 'month' => $c->startOfMonth()->toDateString(), default => $date
            };
            $buckets[$key] ??= ['orders' => 0, 'net' => Money::of('0')];
            $buckets[$key]['orders'] += $v['orders'];
            $buckets[$key]['net'] = $buckets[$key]['net']->plus(Money::of($v['net']));
        }
        $series = [];
        foreach ($buckets as $date => $b) {
            $series[] = ['date' => $date, 'orders' => $b['orders'], 'net' => Money::str($b['net']), 'avg_order_value' => self::avg($b['net'], $b['orders'])];
        }
        $trend = Estimates::trend(array_map(fn ($v) => self::avg($v['net'], $v['orders']), $daily));

        return $this->respond($scope, 'aov-trend', 'Average order value (net ÷ paid orders) per '.$g.' of the business date; weeks start on Monday. '
            .'Null when there were no orders. The trend is an estimate over daily values.',
            ['granularity' => $g, 'series' => $series, 'estimate' => ['trend' => $trend]], $series);
    }

    public function branchComparison(Request $request): Response
    {
        $scope = $this->scope($request, 'reports.compare');
        [$ot, $args] = ReportQueries::orders($scope->branchIds, $scope->from, $scope->to);
        $sales = collect(ReportQueries::select("SELECT branch_id, count(*) AS orders, sum(gross) AS gross, sum(discounts) AS discounts, sum(net) AS net FROM {$ot} GROUP BY 1", $args))->keyBy('branch_id');
        $chan = collect(ReportQueries::select("SELECT DISTINCT ON (branch_id) branch_id, channel FROM (SELECT branch_id, channel, sum(net) AS net FROM {$ot} GROUP BY 1, 2) c
            ORDER BY branch_id, net DESC, channel", $args))->pluck('channel', 'branch_id');
        $voids = collect(ReportQueries::select('SELECT o.branch_id, count(*) AS lines, count(*) FILTER (WHERE ol.voided_at IS NOT NULL) AS voided
            FROM orders o JOIN order_lines ol ON ol.order_id = o.id AND ol.deleted_at IS NULL AND ol.approved_at IS NOT NULL
            WHERE o.branch_id IN '.ReportQueries::in($scope->branchIds).' AND o.business_date BETWEEN ? AND ? GROUP BY 1',
            [...$scope->branchIds, $scope->from, $scope->to]))->keyBy('branch_id');

        $rows = [];
        foreach (Branch::query()->whereIn('id', $scope->branchIds)->orderBy('name')->get(['id', 'name']) as $b) {
            $s = $sales[$b->id] ?? null;
            $orders = (int) ($s->orders ?? 0);
            $rows[] = ['branch_id' => $b->id, 'name' => $b->name, 'orders' => $orders, 'net' => Money::str($s->net ?? '0'),
                'avg_order_value' => self::avg($s->net ?? '0', $orders), 'discount_pct' => self::pct($s->discounts ?? '0', $s->gross ?? '0'),
                'void_pct' => self::pct($voids[$b->id]->voided ?? 0, $voids[$b->id]->lines ?? 0), 'top_channel' => $chan[$b->id] ?? null];
        }
        usort($rows, fn ($a, $b) => BigDecimal::of($b['net'])->compareTo($a['net']) ?: strcmp($a['name'], $b['name']));
        foreach ($rows as $i => &$r) {
            $r = ['rank' => $i + 1] + $r;
        }
        unset($r);

        return $this->respond($scope, 'branch-comparison', 'Per branch, paid orders by business date: net, AOV (net ÷ orders), discount % (discounts ÷ gross), '
            .'void % (voided lines ÷ all lines on orders of those dates) and the channel with the most net. Ranked by net.', ['rows' => $rows], $rows);
    }

    public function estimates(Request $request): Response
    {
        $scope = $this->scope($request);
        $metric = $request->query('metric', 'net');
        if (! in_array($metric, ['net', 'orders', 'aov'], true)) {
            throw new RuleViolation('invalid_metric', 'Metric must be net, orders or aov.', 422);
        }
        if ($scope->csv) {
            // Aegis M14a L3: estimates are not report rows; a header-only file would mislead.
            throw new RuleViolation('csv_not_supported', 'Estimates cannot be downloaded as CSV.', 422);
        }
        // Aegis M14a L1: 28 days of history before the range, but the whole read stays within 366 days.
        $to = CarbonImmutable::parse($scope->to);
        $start = max(min(CarbonImmutable::parse($scope->from)->subDays(28)->toDateString(), $to->subDays(27)->toDateString()), $to->subDays(365)->toDateString());
        $daily = $this->daily($scope->branchIds, $start, $scope->to);
        // Days without orders have no value (closed); orders keeps 0 out of the samples the same way.
        $value = fn ($v) => $v['orders'] === 0 ? null : match ($metric) {
            'orders' => (string) $v['orders'], 'aov' => self::avg($v['net'], $v['orders']), default => $v['net']
        };
        $all = array_map($value, $daily);
        $inRange = array_filter($all, fn ($d) => $d >= $scope->from, ARRAY_FILTER_USE_KEY);

        return $this->respond($scope, 'estimates', 'Estimates for '.$metric.' per business date; each block states its rule. Days without paid orders have no value.',
            ['metric' => $metric, 'trend' => Estimates::trend($inRange), 'anomalies' => Estimates::anomalies($all, $scope->from, $scope->to),
                'forecast' => Estimates::forecast($all, $scope->to)], []);
    }

    /** Today / yesterday / same weekday last week across every branch in scope (reports.compare + dashboard.view). */
    public function consolidated(Request $request, PosService $pos, TenantManager $tenants, Entitlements $entitlements, InventoryService $inventory): Response
    {
        $user = $request->user();
        $ids = array_values(array_intersect($this->access->branchIds($user, 'reports.compare'), $this->access->branchIds($user, 'dashboard.view')));
        if ($ids === []) {
            throw new AuthorizationException;
        }
        sort($ids);
        // Aegis M14a L2: 30 s cache per tenant + user + branch set; the tenant id is in the key.
        $key = 'm14a:consolidated:'.$tenants->current()?->id.':'.$user->id.':'.sha1(implode(',', $ids));

        [$data, $meta] = Cache::remember($key, 30, fn () => $this->buildConsolidated($user, $ids, $pos, $tenants, $entitlements, $inventory));

        return ApiResponse::ok($data, 'OK', 200, $meta);
    }

    private function buildConsolidated($user, array $ids, PosService $pos, TenantManager $tenants, Entitlements $entitlements, InventoryService $inventory): array
    {
        $branches = Branch::query()->whereIn('id', $ids)->orderBy('name')->get();
        $periods = ['today' => 0, 'yesterday' => 1, 'last_week' => 7];
        $out = [];
        foreach ($periods as $p => $back) {
            $tot = ['orders' => 0, 'net' => Money::of('0')];
            $chan = array_fill_keys(ReportQueries::CHANNELS, ['orders' => 0, 'net' => Money::of('0')]);
            $byBranch = [];
            foreach ($branches as $b) {
                $date = CarbonImmutable::parse($pos->businessDate($b))->subDays($back)->toDateString();
                [$ot, $args] = ReportQueries::orders([$b->id], $date, $date);
                $bo = 0;
                $bn = Money::of('0');
                foreach (ReportQueries::select("SELECT channel, count(*) AS orders, sum(net) AS net FROM {$ot} GROUP BY 1", $args) as $r) {
                    $chan[$r->channel]['orders'] += (int) $r->orders;
                    $chan[$r->channel]['net'] = $chan[$r->channel]['net']->plus(Money::of($r->net));
                    $bo += (int) $r->orders;
                    $bn = $bn->plus(Money::of($r->net));
                }
                $tot['orders'] += $bo;
                $tot['net'] = $tot['net']->plus($bn);
                $byBranch[] = ['branch_id' => $b->id, 'name' => $b->name, 'business_date' => $date, 'orders' => $bo, 'net' => Money::str($bn), 'avg_order_value' => self::avg($bn, $bo)];
            }
            $out[$p] = ['net' => Money::str($tot['net']), 'orders' => $tot['orders'], 'avg_order_value' => self::avg($tot['net'], $tot['orders']),
                'by_channel' => array_map(fn ($c, $v) => ['channel' => $c, 'orders' => $v['orders'], 'net' => Money::str($v['net'])], array_keys($chan), $chan),
                'by_branch' => $byBranch];
        }
        $open = DB::connection('tenant')->table('orders')->whereIn('branch_id', $ids)->whereIn('status', ['open', 'billed'])->count();
        $low = null;
        if ($entitlements->allows($tenants->current(), 'inventory')) {
            $low = 0;
            foreach ($branches as $b) {
                if ($this->access->allows($user, 'inventory.view', $b->business_id, $b->id)) {
                    $low += $inventory->stockQuery($b)->whereRaw(InventoryService::LOW_SQL)->count();
                }
            }
        }

        return [$out + ['open_orders' => $open, 'low_stock_count' => $low],
            ['branch_ids' => $ids, 'timezones' => $branches->pluck('timezone', 'id')->all(), 'generated_at' => now()->toIso8601String(),
                'definition' => 'Paid orders per branch business date (today, yesterday, same weekday last week); net and AOV as the channel report. Open orders = open or billed now. Cached for 30 seconds.']];
    }
}
