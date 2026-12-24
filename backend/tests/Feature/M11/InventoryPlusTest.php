<?php

use App\Modules\Inventory\InventoryService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../M7/Setup.php';

/** M11d inventory+ (docs/m11-spec.md decision 5, slice d): average cost, batches/expiry, transfers, production, usage variance, movement report. */
beforeEach(function () {
    m7Setup($this);
    $this->db = fn () => DB::connection('tenant');
    $this->k = "/branches/{$this->kandy->id}";
    $this->q = ['branch_id' => $this->main->id];
    $this->key = fn () => ['Idempotency-Key' => (string) Str::uuid()];
    $this->store = fn (string $branchId) => ($this->in)(fn () => InventoryService::defaultLocationId($this->biz, $branchId));
    /** [on_hand, avg_unit_cost] of one item in one store. */
    $this->bal = fn (string $item, string $location) => ($this->in)(function () use ($item, $location) {
        $r = ($this->db)()->table('stock_balances')->where('inventory_item_id', $item)->where('location_id', $location)->first();

        return [(string) ($r->quantity_on_hand ?? '0.000'), $r?->avg_unit_cost === null ? null : (string) $r->avg_unit_cost];
    });
    $this->supplier = ($this->req)('manager', 'POST', '/suppliers', $this->q + ['supplier_code' => 'ACME', 'name' => 'Acme'])->assertCreated()->json('data.id');
    /** Approved PO for [item => [qty, cost]]; returns the PO with lines. */
    $this->placed = function (array $lines) {
        $po = ($this->req)('manager', 'POST', "{$this->b}/purchase-orders", ['supplier_id' => $this->supplier, 'items' => array_map(fn ($id, $l) => ['inventory_item_id' => $id,
            'quantity' => $l[0], 'unit_cost' => $l[1]], array_keys($lines), $lines)])->assertCreated()->json('data');
        ($this->req)('manager', 'POST', "{$this->b}/purchase-orders/{$po['id']}/submit")->assertOk()->assertJsonPath('data.status', 'approved');

        return ($this->req)('manager', 'GET', "{$this->b}/purchase-orders/{$po['id']}")->json('data');
    };
    $this->receive = fn (array $po, string $item, array $line) => ($this->req)('manager', 'POST', "{$this->b}/purchase-orders/{$po['id']}/receipts",
        ['items' => [$line + ['purchase_order_item_id' => collect($po['items'])->firstWhere('inventory_item_id', $item)['id']]]], ($this->key)())->assertCreated()->json('data');
});

it('keeps a weighted average cost per store from receipts, records cost on movements, and lists batches by expiry', function () {
    $rice = ($this->stockItem)('RICE', 'kg', ['standard_cost' => '200']);
    ($this->opening)($rice, '10');
    $main = ($this->store)($this->main->id);
    $po = ($this->placed)([$rice => ['10', '180']]);
    $g1 = ($this->receive)($po, $rice, ['quantity' => '4', 'batch_number' => 'B1', 'expiry_date' => now()->addDays(5)->toDateString()]);
    expect($g1['items'][0]['batch_number'])->toBe('B1')->and(($this->bal)($rice, $main))->toBe(['14.000', '194.2857']); // (10×200 + 4×180) / 14
    $g2 = ($this->receive)($po, $rice, ['quantity' => '6', 'unit_cost' => '230', 'batch_number' => 'B2', 'expiry_date' => now()->addDays(60)->toDateString()]);
    expect(($this->bal)($rice, $main))->toBe(['20.000', '205.0000']);

    ($this->req)('manager', 'POST', "{$this->b}/supplier-returns", ['supplier_id' => $this->supplier, 'goods_receipt_id' => $g2['id'], 'reason' => 'Damaged',
        'items' => [['inventory_item_id' => $rice, 'quantity' => '2']]], ($this->key)())->assertCreated();
    expect(($this->bal)($rice, $main))->toBe(['18.000', '205.0000']); // returns leave the average alone
    ($this->in)(function () use ($g2) {
        $costs = ($this->db)()->table('stock_movements')->where('reference_id', $g2['id'])->pluck('unit_cost')->all();
        expect($costs)->toBe(['230.0000'])->and(($this->db)()->table('stock_movements')->whereNull('unit_cost')->where('created_at', '>=', now()->subMinute())->count())->toBe(0);
    });

    // On-hand 18 = newest first: 4 left of B2, then 4 of B1, the rest (10) is opening stock without a batch.
    $soon = ($this->req)('manager', 'GET', "{$this->b}/stock/expiring?days=30")->assertOk()->json('data');
    expect($soon)->toHaveCount(1)->and($soon[0]['batch_number'])->toBe('B1')->and($soon[0]['estimated_remaining'])->toBe('4.000')
        ->and($soon[0]['days_left'])->toBe(5)->and($soon[0]['expired'])->toBeFalse();
    $all = ($this->req)('manager', 'GET', "{$this->b}/stock/expiring?days=90")->json('data');
    expect(array_column($all, 'batch_number'))->toBe(['B1', 'B2'])->and($all[1]['estimated_remaining'])->toBe('4.000');
    ($this->req)('cashier', 'GET', "{$this->b}/stock/expiring")->assertStatus(403);
});

it('moves stock between stores at once and between branches through in transit, carrying the average cost', function () {
    $cola = ($this->stockItem)('COLA');
    ($this->opening)($cola, '20');
    ($this->receive)(($this->placed)([$cola => ['10', '50']]), $cola, ['quantity' => '10']);
    $main = ($this->store)($this->main->id);
    $kandy = ($this->store)($this->kandy->id);
    $bar = ($this->req)('manager', 'POST', "{$this->b}/inventory/locations", ['name' => 'Bar'])->assertCreated()->json('data.id');
    $items = fn (string $q) => [['inventory_item_id' => $cola, 'quantity' => $q]];

    $t = ($this->req)('manager', 'POST', "{$this->b}/stock/transfers", ['to_location_id' => $bar, 'items' => $items('5')], ($this->key)())
        ->assertCreated()->assertJsonPath('data.status', 'received')->assertJsonPath('data.is_internal', true)->json('data');
    expect($t['transfer_number'])->toBe('TRF-000001')->and($t['total_cost'])->toBe('250.00')
        ->and(($this->bal)($cola, $main))->toBe(['25.000', '50.0000'])->and(($this->bal)($cola, $bar))->toBe(['5.000', '50.0000']);
    ($this->req)('manager', 'POST', "{$this->b}/stock/transfers", ['items' => $items('1')])->assertStatus(422)->assertJsonPath('error.code', 'transfer_same_store');
    ($this->req)('manager', 'POST', "{$this->b}/stock/transfers", ['from_location_id' => $bar, 'to_location_id' => $bar, 'items' => $items('1')])
        ->assertStatus(422)->assertJsonPath('error.code', 'transfer_same_store');
    ($this->req)('cashier', 'POST', "{$this->b}/stock/transfers", ['to_location_id' => $bar, 'items' => $items('1')])->assertStatus(403);

    $x = ($this->req)('manager', 'POST', "{$this->b}/stock/transfers", ['to_branch_id' => $this->kandy->id, 'items' => $items('4')], ($this->key)())
        ->assertCreated()->assertJsonPath('data.status', 'in_transit')->json('data');
    expect(($this->bal)($cola, $main)[0])->toBe('21.000')->and(($this->bal)($cola, $kandy)[0])->toBe('0.000');
    expect(($this->req)('kandy.manager', 'GET', "{$this->k}/stock/transfers?direction=in")->json('data.0.id'))->toBe($x['id']);
    ($this->req)('manager', 'POST', "{$this->k}/stock/transfers/{$x['id']}/receive")->assertStatus(403); // MAIN manager has no Kandy scope
    ($this->req)('kandy.manager', 'POST', "{$this->k}/stock/transfers/{$x['id']}/cancel")->assertStatus(404)->assertJsonPath('error.code', 'transfer_not_found');
    ($this->req)('kandy.manager', 'POST', "{$this->k}/stock/transfers/{$x['id']}/receive")->assertOk()->assertJsonPath('data.status', 'received');
    expect(($this->bal)($cola, $kandy))->toBe(['4.000', '50.0000']);
    ($this->req)('kandy.manager', 'POST', "{$this->k}/stock/transfers/{$x['id']}/receive")->assertStatus(409)->assertJsonPath('error.code', 'transfer_not_in_transit');

    $y = ($this->req)('manager', 'POST', "{$this->b}/stock/transfers", ['to_branch_id' => $this->kandy->id, 'items' => $items('3')])->assertCreated()->json('data');
    ($this->req)('manager', 'POST', "{$this->b}/stock/transfers/{$y['id']}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
    expect(($this->bal)($cola, $main))->toBe(['21.000', '50.0000'])->and(($this->ledgerSum)($cola))->toBe('26.000'); // 21 main + 5 bar
    ($this->req)('manager', 'POST', "{$this->b}/stock/transfers", ['to_branch_id' => (string) Str::uuid7(), 'items' => $items('1')])
        ->assertStatus(422)->assertJsonPath('error.code', 'transfer_branch_invalid');
    ($this->in)(fn () => expect(($this->db)()->table('audit_logs')->where('action', 'inventory.transfer_received')->count())->toBe(2));
});

it('produces a prep recipe into its output item at input cost, and sales of a dish using it deduct the prepared stock', function () {
    $rice = ($this->stockItem)('RICE', 'kg', ['standard_cost' => '200']);
    $oil = ($this->stockItem)('OIL', 'l', ['standard_cost' => '800']);
    $sauce = ($this->stockItem)('SAUCE', 'kg');
    ($this->opening)($rice, '100');
    ($this->opening)($oil, '20');
    $main = ($this->store)($this->main->id);
    $lines = [['inventory_item_id' => $rice, 'quantity' => '1'], ['inventory_item_id' => $oil, 'quantity' => '0.5']];
    $prep = ($this->req)('manager', 'POST', '/recipes', $this->q + ['name' => 'Sauce', 'yield_quantity' => '2', 'output_item_id' => $sauce, 'lines' => $lines])
        ->assertCreated()->assertJsonPath('data.output_item_id', $sauce)->json('data');
    ($this->req)('manager', 'POST', "{$this->b}/stock/production", ['recipe_id' => $prep['id'], 'quantity' => '4'])->assertStatus(409)->assertJsonPath('error.code', 'recipe_not_active');
    ($this->req)('manager', 'POST', "/recipes/{$prep['id']}/activate", $this->q)->assertOk();

    $p = ($this->req)('kitchen', 'POST', "{$this->b}/stock/production", ['recipe_id' => $prep['family_id'], 'quantity' => '4'], ($this->key)())->assertCreated()->json('data');
    expect($p['production_number'])->toBe('PRD-000001')->and($p['total_cost'])->toBe('1200.00')->and($p['output_unit_cost'])->toBe('300.0000')
        ->and(collect($p['inputs'])->pluck('base_quantity', 'inventory_item_id')->all())->toEqual([$rice => '2.000', $oil => '1.000'])
        ->and(($this->bal)($sauce, $main))->toBe(['4.000', '300.0000'])->and(($this->bal)($rice, $main)[0])->toBe('98.000')->and(($this->bal)($oil, $main)[0])->toBe('19.000');
    ($this->req)('cashier', 'POST', "{$this->b}/stock/production", ['recipe_id' => $prep['id'], 'quantity' => '1'])->assertStatus(403);

    $plain = ($this->req)('manager', 'POST', '/recipes', $this->q + ['name' => 'Plain', 'lines' => $lines])->assertCreated()->json('data');
    ($this->req)('manager', 'POST', "/recipes/{$plain['id']}/activate", $this->q)->assertOk();
    ($this->req)('manager', 'POST', "{$this->b}/stock/production", ['recipe_id' => $plain['id'], 'quantity' => '1'])->assertStatus(422)->assertJsonPath('error.code', 'recipe_no_output');

    $dish = ($this->req)('manager', 'POST', "/menu-items/{$this->ids['teaItem']}/recipes", $this->q + ['lines' => [['sub_family_id' => $prep['family_id'], 'quantity' => '0.5']]])
        ->assertCreated()->json('data');
    ($this->req)('manager', 'POST', "/recipes/{$dish['id']}/activate", $this->q)->assertOk();
    ($this->paid)([($this->teaLine)(2)]);
    expect(($this->bal)($sauce, $main)[0])->toBe('3.000')->and(($this->bal)($rice, $main)[0])->toBe('98.000');
    expect(($this->req)('manager', 'GET', "{$this->b}/stock/production")->json('data.0.output_item_name'))->toBe('SAUCE');
});

it('reports theoretical vs actual usage and stock movements per item for a date range', function () {
    $cola = ($this->stockItem)('COLA', 'bottle', ['standard_cost' => '100']);
    ($this->opening)($cola, '50');
    ($this->link)($this->ids['teaItem'], [$cola => '1']);
    ($this->paid)([($this->teaLine)(3)]);
    ($this->req)('manager', 'POST', "{$this->b}/stock/wastage", ['reason' => 'spoiled', 'items' => [['inventory_item_id' => $cola, 'quantity' => '2']]])->assertCreated();
    ($this->req)('manager', 'POST', "{$this->b}/stock/adjustments", ['reason' => 'Found broken', 'items' => [['inventory_item_id' => $cola, 'delta' => '-1']]])->assertCreated();
    $today = now($this->main->timezone ?: config('app.timezone'))->toDateString();

    $u = ($this->req)('manager', 'GET', "{$this->b}/stock/usage-variance?from={$today}&to={$today}")->assertOk()->json('data');
    $row = collect($u['rows'])->firstWhere('inventory_item_id', $cola);
    expect($row['theoretical_quantity'])->toBe('3.000')->and($row['wastage_quantity'])->toBe('2.000')->and($row['adjustment_quantity'])->toBe('1.000')
        ->and($row['actual_quantity'])->toBe('6.000')->and($row['variance_quantity'])->toBe('3.000')->and($row['variance_percent'])->toBe('100.00')
        ->and($row['variance_value'])->toBe('300.00')->and($u['totals']['actual_value'])->toBe('600.00');

    $m = ($this->req)('manager', 'GET', "{$this->b}/stock/movement-report?from={$today}&to={$today}")->assertOk()->json('data');
    $row = collect($m['rows'])->firstWhere('inventory_item_id', $cola);
    expect($row['opening'])->toBe('0.000')->and($row['in'])->toBe('50.000')->and($row['out'])->toBe('6.000')->and($row['closing'])->toBe('44.000')
        ->and($row['by_type']['sale']['out'])->toBe('3.000')->and($row['by_type']['opening']['in'])->toBe('50.000')->and($row['closing_value'])->toBe('4400.00');
    $later = now()->addDays(2)->toDateString();
    expect(collect(($this->req)('manager', 'GET', "{$this->b}/stock/movement-report?from={$later}&to={$later}")->json('data.rows'))
        ->firstWhere('inventory_item_id', $cola)['opening'])->toBe('44.000');
    ($this->req)('manager', 'GET', "{$this->b}/stock/movement-report?from={$today}&to=2020-01-01")->assertStatus(422);
    ($this->req)('cashier', 'GET', "{$this->b}/stock/usage-variance")->assertStatus(403);
    ($this->req)('kandy.manager', 'GET', "{$this->b}/stock/movement-report")->assertStatus(403);
});
