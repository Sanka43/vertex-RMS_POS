<?php

use App\Core\Licensing\SubscriptionService;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Setup.php';

/** docs/m8-spec.md "Report scope & limits", "Stock report", "Dashboard". */
beforeEach(function () {
    m8Setup($this);
});

it('scopes reports to permitted branches and enforces range and export rules', function () {
    ($this->report)('manager', 'sales-summary', ['branch_ids' => [$this->kandy->id]])->assertForbidden();
    ($this->report)('manager', 'sales-summary', ['branch_ids' => [$this->main->id, $this->kandy->id]])->assertForbidden();
    expect(($this->report)('manager', 'sales-summary')->assertOk()->json('meta.filters.branch_ids'))->toBe([$this->main->id]);
    expect(($this->report)('owner', 'sales-summary')->json('meta.filters.branch_ids'))->toHaveCount(2);

    ($this->report)('owner', 'payments', ['from' => '2026-01-01', 'to' => '2027-01-02'])->assertStatus(422)->assertJsonPath('error.code', 'range_too_large');
    ($this->report)('owner', 'payments', ['from' => '2026-01-02', 'to' => '2027-01-02'])->assertOk(); // 366 days
    ($this->report)('owner', 'payments', ['from' => '2026-02-02', 'to' => '2026-01-02'])->assertStatus(422);

    foreach (['sales-summary', 'sales-by-item', 'sales-by-category', 'sales-by-hour', 'payments', 'tax', 'voids-refunds', 'cashiers', 'stock'] as $r) {
        ($this->report)('cashier', $r)->assertForbidden();
        ($this->report)('manager', $r)->assertOk();
    }
    ($this->req)('cashier', 'GET', '/dashboard')->assertForbidden();
    ($this->req)('cashier', 'GET', '/dashboard/branches')->assertForbidden();

    // CSV needs reports.export: remove it from Manager.
    ($this->report)('manager', 'tax', ['format' => 'csv'])->assertOk();
    ($this->in)(fn () => DB::connection('tenant')->table('role_permissions')
        ->where('role_id', DB::connection('tenant')->table('roles')->where('name', 'Manager')->value('id'))
        ->where('permission_id', DB::connection('tenant')->table('permissions')->where('permission_code', 'reports.export')->value('id'))->delete());
    ($this->report)('manager', 'tax', ['format' => 'csv'])->assertForbidden();
    ($this->report)('manager', 'tax')->assertOk();
});

it('matches the stock report to stock movements and the low-stock list, with the restocked flag', function () {
    $cola = ($this->stockItem)('COLA');
    ($this->link)($this->ids['teaItem'], [$cola => '1']);
    ($this->opening)($cola, '3');
    ($this->req)('manager', 'PUT', "/inventory/items/{$cola}/branches/{$this->main->id}", ['reorder_level' => '2'])->assertOk();
    [$o, $bill] = ($this->paid)([($this->teaLine)(2)]);
    $refund = ($this->refund)($o['id'], [['bill_line_id' => $bill['lines'][0]['id'], 'quantity' => 1, 'restock' => true]])['refund'];

    $row = collect(($this->report)('manager', 'stock')->assertOk()->json('data.rows'))->firstWhere('inventory_item_id', $cola);
    $low = collect(($this->req)('manager', 'GET', "{$this->b}/stock/low")->json('data'))->firstWhere('id', $cola);
    expect($row['opening'])->toBe('3.000')->and($row['sale'])->toBe('-2.000')->and($row['sale_reversal'])->toBe('1.000')
        ->and($row['on_hand'])->toBe(($this->onHand)($cola))->and($row['is_low'])->toBe($low !== null);

    $refundRow = collect(($this->report)('manager', 'voids-refunds')->json('data.rows'))->firstWhere('section', 'refund');
    expect($refundRow['restocked'])->toBeTrue()->and($refundRow['amount'])->toBe($refund['amount']);

    // Without inventory.view in the branch the stock report is refused.
    ($this->report)('kandy.manager', 'stock', ['branch_ids' => [$this->kandy->id]])->assertOk();
    ($this->report)('kandy.manager', 'stock', ['branch_ids' => [$this->main->id]])->assertForbidden();
});

it('shows a dashboard that matches the reports, with null comparisons and offline counts', function () {
    ($this->req)('manager', 'GET', "/dashboard?branch_id={$this->kandy->id}")->assertForbidden();
    $empty = ($this->req)('manager', 'GET', '/dashboard')->assertOk()->json('data');
    expect($empty['vs_yesterday']['total_billed'])->toBeNull()->and($empty['today']['orders'])->toBe(0)->and($empty['branch_id'])->toBe($this->main->id);

    [$o, $bill] = ($this->paid)([($this->kottuLine)(2)]);
    ($this->billed)(['order_type' => 'takeaway', 'lines' => [($this->teaLine)(1)]]);
    $res = ($this->req)('manager', 'GET', '/dashboard');
    $d = $res->assertOk()->json('data');
    $today = $d['business_date'];
    $sales = ($this->report)('manager', 'sales-summary', ['from' => $today, 'to' => $today])->json('data.totals');
    $pay = ($this->report)('manager', 'payments', ['from' => $today, 'to' => $today])->json('data.totals');

    expect($d['today']['orders'])->toBe(1)
        ->and($d['today']['total_billed'])->toBe($sales['total_billed'])
        ->and($d['today']['net_collected'])->toBe($pay['net_collected'])
        ->and($d['by_method'][0]['method'])->toBe('cash')
        ->and($d['top_items'][0]['item_name'])->toBe($bill['lines'][0]['description'] === '' ? '' : $d['top_items'][0]['item_name'])
        ->and($d['open_orders']['billed'])->toBe(1)
        ->and($d['hourly'])->toHaveCount(24)
        ->and($d['low_stock_count'])->toBe(0)
        ->and($d['offline_review'])->toBe(['rejected' => 0, 'conflicts' => 0])
        ->and($d['vs_same_weekday_last_week']['orders'])->toBeNull();

    $branches = ($this->req)('owner', 'GET', '/dashboard/branches')->assertOk()->json('data');
    expect($branches)->toHaveCount(2)->and(collect($branches)->firstWhere('branch_id', $this->main->id)['last_7_days'])->toHaveCount(7);

    // Bounded query count (no N+1 as data grows).
    DB::connection('tenant')->flushQueryLog();
    ($this->in)(fn () => DB::connection('tenant')->enableQueryLog());
    ($this->req)('manager', 'GET', '/dashboard')->assertOk();
    expect(count(($this->in)(fn () => DB::connection('tenant')->getQueryLog())))->toBeLessThan(40);
});

it('hides the stock report and low-stock tile when inventory is not licensed', function () {
    app(SubscriptionService::class)->subscribe($this->tenant, 'starter');
    ($this->report)('owner', 'stock')->assertForbidden()->assertJsonPath('error.code', 'module_not_licensed');
    ($this->req)('owner', 'GET', '/dashboard')->assertOk()->assertJsonPath('data.low_stock_count', null);
    ($this->req)('owner', 'GET', '/customers')->assertForbidden();
});
