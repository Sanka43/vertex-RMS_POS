<?php

use App\Modules\Reports\Estimates;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../M8/Setup.php';

/** docs/m14-spec.md "a. Tests": channel split, timezone, ranges, peak hours, AOV, estimates, scope, CSV, licence. */
beforeEach(function () {
    m8Setup($this);
    // Fixed times a few days ahead (going back before the subscription start would lock the tenant).
    $this->base = CarbonImmutable::now('UTC')->addDays(3)->startOfDay();
    $this->at = function (CarbonImmutable $t) {
        $this->travelTo($t);
        $this->tokens = [];
    };
    $this->setSource = fn (string $order, string $source) => ($this->in)(fn () => DB::connection('tenant')->table('order_lines')
        ->where('order_id', $order)->update(['source' => $source]));
    $this->dropPermission = fn (string $role, string $code) => ($this->in)(fn () => DB::connection('tenant')->table('role_permissions')
        ->where('role_id', DB::connection('tenant')->table('roles')->where('name', $role)->value('id'))
        ->where('permission_id', DB::connection('tenant')->table('permissions')->where('permission_code', $code)->value('id'))->delete());
});

it('splits sales by channel so the channels add up to the sales summary', function () {
    ($this->at)($this->base->setTime(4, 0)); // 09:30 Colombo
    [$a] = ($this->paid)([($this->kottuLine)(2), ($this->teaLine)(1)]);
    [$b] = ($this->paid)([($this->teaLine)(3)]);
    [$c] = ($this->paid)([($this->kottuLine)(1)]);
    [$d] = ($this->paid)([($this->teaLine)(1)]);
    ($this->billed)(['order_type' => 'takeaway', 'lines' => [($this->kottuLine)(5)]]); // unpaid: excluded
    ($this->setSource)($b['id'], 'kiosk');
    ($this->setSource)($c['id'], 'online');
    ($this->setSource)($d['id'], 'qr');
    $day = $this->base->toDateString();
    $q = ['from' => $day, 'to' => $day];

    $res = ($this->report)('manager', 'sales-by-channel', $q + ['granularity' => 'day'])->assertOk();
    $rows = collect($res->json('data.rows'))->keyBy('channel');
    $sum = ($this->report)('manager', 'sales-summary', $q)->json('data.totals');

    expect($rows->keys()->all())->toBe(['pos', 'qr', 'online', 'kiosk'])
        ->and($rows->sum('orders'))->toBe(4)->and($rows->every(fn ($r) => $r['orders'] === 1))->toBeTrue()
        ->and($res->json('data.totals.net'))->toBe($sum['net_sales'])
        ->and($res->json('data.totals.orders'))->toBe($sum['orders'])
        ->and(bcadd(bcadd($rows['pos']['net'], $rows['qr']['net'], 2), bcadd($rows['online']['net'], $rows['kiosk']['net'], 2), 2))->toBe($sum['net_sales'])
        ->and($rows['pos']['avg_order_value'])->toBe($rows['pos']['net'])
        ->and($res->json('data.series'))->toHaveCount(4)
        ->and($res->json('meta.timezone'))->toBe('Asia/Colombo');
    foreach ($rows as $r) {
        expect($r['net'])->toMatch('/^\d+\.\d{2}$/')->and($r['gross'])->toBeString()->and($r['share_pct'])->toMatch('/^\d+\.\d{2}$/');
    }

    // Empty range: zero totals, null averages, 200.
    $empty = ($this->report)('manager', 'sales-by-channel', ['from' => $this->base->addDays(5)->toDateString(), 'to' => $this->base->addDays(5)->toDateString()])->assertOk();
    expect($empty->json('data.totals.net'))->toBe('0.00')->and($empty->json('data.rows.0.avg_order_value'))->toBeNull()->and($empty->json('data.rows.0.share_pct'))->toBeNull();
});

it('buckets by the branch local day and hour, both sides of local midnight', function () {
    // 23:30 UTC on D = 05:00 on D+1 in Colombo.
    ($this->at)($this->base->setTime(23, 30));
    ($this->paid)([($this->teaLine)(1)]);
    // 18:20 UTC on D = 23:50 on D in Colombo.
    ($this->at)($this->base->setTime(18, 20));
    ($this->paid)([($this->teaLine)(2)]);
    $D = $this->base->toDateString();
    $D1 = $this->base->addDay();

    expect(($this->report)('manager', 'sales-by-channel', ['from' => $D, 'to' => $D])->json('data.totals.orders'))->toBe(1)
        ->and(($this->report)('manager', 'sales-by-channel', ['from' => $D1->toDateString(), 'to' => $D1->toDateString()])->json('data.totals.orders'))->toBe(1);

    $grid = collect(($this->report)('manager', 'peak-hours', ['from' => $D, 'to' => $D1->toDateString()])->assertOk()->json('data.grid'));
    expect($grid)->toHaveCount(168)
        ->and($grid->firstWhere(fn ($c) => $c['weekday'] === $D1->dayOfWeekIso - 1 && $c['hour'] === 5)['orders'])->toBe(1)
        ->and($grid->firstWhere(fn ($c) => $c['weekday'] === $this->base->dayOfWeekIso - 1 && $c['hour'] === 23)['orders'])->toBe(1);

    // sales-by-hour (M8) shares the query and keeps 1 = Monday.
    $hours = collect(($this->report)('manager', 'sales-by-hour', ['from' => $D, 'to' => $D1->toDateString()])->json('data.rows'));
    expect($hours->firstWhere('hour', 5)['weekday'])->toBe($D1->dayOfWeekIso);

    // Mixed zones: each branch is read in its own zone; meta lists them.
    ($this->in)(fn () => DB::connection('tenant')->table('branches')->where('id', $this->kandy->id)->update(['timezone' => 'Asia/Dubai']));
    $meta = ($this->report)('owner', 'peak-hours', ['from' => $D, 'to' => $D1->toDateString()])->json('meta');
    expect($meta['timezone'])->toBe('per branch')->and($meta['timezones'][$this->kandy->id])->toBe('Asia/Dubai');
    ($this->in)(fn () => DB::connection('tenant')->table('branches')->where('id', $this->main->id)->update(['timezone' => 'UTC']));
    $utc = collect(($this->report)('manager', 'peak-hours', ['from' => $D, 'to' => $D1->toDateString()])->json('data.grid'));
    expect($utc->firstWhere(fn ($c) => $c['weekday'] === $D1->dayOfWeekIso - 1 && $c['hour'] === 23)['orders'])->toBe(1);
});

it('enforces range, channel and metric rules', function () {
    foreach (['sales-by-channel', 'peak-hours', 'aov-trend', 'estimates', 'branch-comparison'] as $r) {
        ($this->report)('owner', $r, ['from' => '2026-01-01', 'to' => '2027-01-02'])->assertStatus(422)->assertJsonPath('error.code', 'range_too_large');
        ($this->report)('owner', $r, ['from' => '2026-01-02', 'to' => '2027-01-02'])->assertOk();
        ($this->report)('owner', $r, ['from' => '2026-02-02', 'to' => '2026-01-02'])->assertStatus(422);
    }
    ($this->report)('owner', 'peak-hours', ['channel' => 'phone'])->assertStatus(422)->assertJsonPath('error.code', 'invalid_channel');
    ($this->report)('owner', 'peak-hours', ['channel' => 'kiosk'])->assertOk()->assertJsonPath('data.busiest_weekday', null);
    ($this->report)('owner', 'estimates', ['metric' => 'profit'])->assertStatus(422)->assertJsonPath('error.code', 'invalid_metric');
});

it('ranks top hours and filters peak hours by channel', function () {
    ($this->at)($this->base->setTime(6, 40)); // 12:10 Colombo
    [$a] = ($this->paid)([($this->teaLine)(1)]);
    ($this->paid)([($this->teaLine)(1)]);
    ($this->at)($this->base->setTime(8, 40)); // 14:10
    ($this->paid)([($this->teaLine)(1)]);
    ($this->setSource)($a['id'], 'kiosk');
    $q = ['from' => $this->base->toDateString(), 'to' => $this->base->toDateString()];
    $d = ($this->report)('manager', 'peak-hours', $q)->json('data');
    expect($d['top_hours'][0])->toMatchArray(['weekday' => $this->base->dayOfWeekIso - 1, 'hour' => 12, 'orders' => 2])
        ->and($d['top_hours'][1]['hour'])->toBe(14)->and($d['busiest_weekday'])->toBe($this->base->dayOfWeekIso - 1);
    expect(($this->report)('manager', 'peak-hours', $q + ['channel' => 'kiosk'])->json('data.top_hours'))->toHaveCount(1);
});

it('gives a null AOV on empty days and Monday-start weeks', function () {
    ($this->at)($this->base->setTime(4, 0));
    [, $bill] = ($this->paid)([($this->kottuLine)(2)]);
    $from = $this->base->subDays(9)->toDateString();
    $to = $this->base->addDays(2)->toDateString();
    ($this->at)($this->base->addDays(2)->setTime(4, 0));

    $day = collect(($this->report)('manager', 'aov-trend', ['from' => $from, 'to' => $to])->assertOk()->json('data'));
    $series = collect($day['series']);
    expect($series)->toHaveCount(12)
        ->and($series->firstWhere('date', $from)['avg_order_value'])->toBeNull()
        ->and($series->firstWhere('date', $this->base->toDateString())['orders'])->toBe(1)
        ->and($day['estimate']['trend']['estimate'])->toBeTrue()->and($day['estimate']['trend']['method'])->toBeString();

    $weeks = ($this->report)('manager', 'aov-trend', ['from' => $from, 'to' => $to, 'granularity' => 'week'])->json('data.series');
    foreach ($weeks as $w) {
        expect(CarbonImmutable::parse($w['date'])->dayOfWeekIso)->toBe(1);
    }
    expect(collect($weeks)->sum('orders'))->toBe(1);
});

it('computes deterministic estimates: spike flagged, too few samples ignored, forecast needs two', function () {
    $start = CarbonImmutable::parse('2027-03-01'); // Monday
    $series = [];
    for ($i = 0; $i < 42; $i++) {
        $series[$start->addDays($i)->toDateString()] = $i % 7 === 0 ? (string) (100 + $i % 3) : '50.00';
    }
    $spike = $start->addDays(35)->toDateString(); // 6th Monday
    $series[$spike] = '400.00';
    $from = $start->addDays(28)->toDateString();
    $to = $start->addDays(41)->toDateString();

    $a = Estimates::anomalies($series, $from, $to);
    expect($a['estimate'])->toBeTrue()->and(array_column($a['days'], 'date'))->toBe([$spike]);

    // Only two earlier samples per weekday: nothing flagged.
    $short = array_slice($series, 21, null, true);
    $short[$spike] = '400.00';
    expect(Estimates::anomalies($short, $from, $to)['days'])->toBe([]);

    $f = Estimates::forecast($series, $to);
    expect($f['days'])->toHaveCount(7)->and($f['days'][0]['date'])->toBe($start->addDays(42)->toDateString())
        ->and($f['days'][1]['value'])->toBe('50.00');
    $one = [$to => '10.00'];
    expect(Estimates::forecast($one, $to)['days'][6]['value'])->toBeNull();

    $up = [];
    foreach (range(1, 10) as $i) {
        $up[$start->addDays($i)->toDateString()] = (string) (100 + 10 * $i);
    }
    expect(Estimates::trend($up))->toMatchArray(['direction' => 'up', 'estimate' => true])
        ->and(Estimates::trend(array_slice($up, 0, 6))['direction'])->toBeNull()
        ->and(Estimates::trend(array_fill_keys(array_keys($up), '80.00'))['direction'])->toBe('flat');

    // Endpoint: every block labelled.
    $e = ($this->report)('manager', 'estimates', ['metric' => 'aov'])->assertOk()->json('data');
    expect($e['trend']['estimate'])->toBeTrue()->and($e['anomalies']['estimate'])->toBeTrue()->and($e['forecast']['estimate'])->toBeTrue()
        ->and($e['forecast']['days'])->toHaveCount(7);
});

it('scopes branches and needs reports.compare for comparison and the consolidated dashboard', function () {
    ($this->at)($this->base->setTime(4, 0));
    ($this->paid)([($this->kottuLine)(2)]);
    ($this->paid)([($this->teaLine)(1)]);
    $q = ['from' => $this->base->toDateString(), 'to' => $this->base->toDateString()];

    ($this->report)('manager', 'sales-by-channel', $q + ['branch_id' => $this->kandy->id])->assertForbidden();
    expect(($this->report)('manager', 'sales-by-channel', $q)->json('meta.branch_ids'))->toBe([$this->main->id]);
    foreach (['sales-by-channel', 'peak-hours', 'aov-trend', 'estimates', 'branch-comparison'] as $r) {
        ($this->report)('cashier', $r)->assertForbidden();
    }
    ($this->req)('cashier', 'GET', '/dashboard/consolidated')->assertForbidden();

    $cmp = ($this->report)('owner', 'branch-comparison', $q)->assertOk()->json('data.rows');
    expect($cmp)->toHaveCount(2)->and($cmp[0])->toMatchArray(['rank' => 1, 'branch_id' => $this->main->id, 'orders' => 2, 'top_channel' => 'pos', 'void_pct' => '0.00'])
        ->and($cmp[1]['avg_order_value'])->toBeNull()->and($cmp[1]['net'])->toBe('0.00');

    $cons = ($this->req)('owner', 'GET', '/dashboard/consolidated')->assertOk()->json('data');
    expect($cons['today']['orders'])->toBe(2)->and($cons['today']['by_branch'])->toHaveCount(2)->and($cons['today']['by_channel'])->toHaveCount(4)
        ->and($cons['yesterday']['avg_order_value'])->toBeNull()->and($cons)->toHaveKeys(['last_week', 'open_orders', 'low_stock_count']);
    expect(($this->req)('manager', 'GET', '/dashboard/consolidated')->assertOk()->json('data.today.by_branch'))->toHaveCount(1);

    ($this->dropPermission)('Manager', 'reports.compare');
    ($this->report)('manager', 'branch-comparison', $q)->assertForbidden();
    ($this->req)('manager', 'GET', '/dashboard/consolidated')->assertForbidden();
    ($this->report)('manager', 'sales-by-channel', $q)->assertOk();
});

it('exports CSV with reports.export only and without estimate rows', function () {
    ($this->at)($this->base->setTime(4, 0));
    ($this->paid)([($this->teaLine)(1)]);
    $q = ['from' => $this->base->toDateString(), 'to' => $this->base->toDateString(), 'format' => 'csv'];
    foreach (['sales-by-channel', 'peak-hours', 'aov-trend', 'branch-comparison'] as $r) {
        $csv = ($this->report)('manager', $r, $q)->assertOk()->getContent();
        expect($csv)->not->toContain('estimate')->not->toContain('method');
    }
    expect(($this->report)('manager', 'sales-by-channel', $q)->getContent())->toContain('"total"');
    ($this->dropPermission)('Manager', 'reports.export');
    ($this->report)('manager', 'sales-by-channel', $q)->assertForbidden();
});

it('refuses analytics when the reports module is off', function () {
    $code = DB::connection('control')->table('platform_modules')->where('code', 'reports');
    $code->update(['status' => 'inactive']);
    try {
        ($this->report)('owner', 'sales-by-channel')->assertForbidden();
        ($this->req)('owner', 'GET', '/dashboard/consolidated')->assertForbidden();
    } finally {
        DB::connection('control')->table('platform_modules')->where('code', 'reports')->update(['status' => 'active']);
    }
});

it('adds money without drift across channels, branch comparison and the consolidated dashboard', function () {
    // Tea at 0.10 and kottu at 0.20: each order net is a sum of tenths (pre-tax net).
    ($this->in)(function () {
        $db = DB::connection('tenant');
        $db->table('item_variants')->where('id', $this->ids['tea'])->update(['base_price' => '0.10']);
        $db->table('item_variants')->where('id', $this->ids['kottu'])->update(['base_price' => '0.20']);
        $db->table('modifier_options')->whereIn('id', [$this->ids['mild'], $this->ids['egg']])->update(['price_delta' => '0']);
        $db->table('branch_menu_prices')->whereIn('item_variant_id', [$this->ids['tea'], $this->ids['kottu']])->delete();
    });
    $now = CarbonImmutable::now('Asia/Colombo')->setTime(10, 0)->utc();
    ($this->at)($now);
    $sources = ['pos', 'qr', 'online', 'kiosk'];
    $orders = [];
    foreach (range(0, 11) as $i) {
        $lines = array_merge(array_fill(0, 7, ($this->teaLine)(1)), [($this->kottuLine)(1)], array_fill(0, $i % 3, ($this->teaLine)(1)));
        [$o] = ($this->paid)($lines);
        ($this->setSource)($o['id'], $sources[$i % 4]);
        $orders[] = $o['id'];
    }
    // Exact sum: 12 × (7 × 0.10 + 0.20) + 4 × (0 + 1 + 2) × 0.10 = 12.00 (as float, 0.1 sums drift).
    $expected = (string) BigDecimal::of('0.90')->multipliedBy(12)->plus(BigDecimal::of('0.10')->multipliedBy(12))->toScale(2);
    $day = $now->setTimezone('Asia/Colombo')->toDateString();
    $q = ['from' => $day, 'to' => $day];

    $sum = ($this->report)('owner', 'sales-summary', $q)->json('data.totals.net_sales');
    $chan = ($this->report)('owner', 'sales-by-channel', $q)->json('data');
    $chanSum = array_reduce($chan['rows'], fn ($c, $r) => bcadd($c, $r['net'], 2), '0.00');
    $cmp = collect(($this->report)('owner', 'branch-comparison', $q)->json('data.rows'))->firstWhere('branch_id', $this->main->id);
    $cons = ($this->req)('owner', 'GET', '/dashboard/consolidated')->assertOk()->json('data.today');

    expect($sum)->toBe($expected)
        ->and($chan['totals']['net'])->toBe($expected)->and($chanSum)->toBe($expected)
        ->and($cmp['net'])->toBe($expected)
        ->and($cons['net'])->toBe($expected)
        ->and(array_reduce($cons['by_channel'], fn ($c, $r) => bcadd($c, $r['net'], 2), '0.00'))->toBe($expected);
});
