<?php

use App\Modules\Inventory\InventoryService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../M7/Setup.php';

/** M11 review fixes (docs/m11-security-review.md M1, M2, L2): stock-out documents refuse short stock; GRN return cap; inactive destination. */
beforeEach(function () {
    m7Setup($this);
    $this->db = fn () => DB::connection('tenant');
    $this->q = ['branch_id' => $this->main->id];
    $this->key = fn () => ['Idempotency-Key' => (string) Str::uuid()];
    $this->store = fn (string $branchId) => ($this->in)(fn () => InventoryService::defaultLocationId($this->biz, $branchId));
    $this->qty = fn (string $item, string $location) => ($this->in)(fn () => (string) (($this->db)()->table('stock_balances')
        ->where('inventory_item_id', $item)->where('location_id', $location)->value('quantity_on_hand') ?? '0.000'));
    $this->moves = fn () => ($this->in)(fn () => ($this->db)()->table('stock_movements')->count());
    $this->supplier = ($this->req)('manager', 'POST', '/suppliers', $this->q + ['supplier_code' => 'ACME', 'name' => 'Acme'])->assertCreated()->json('data.id');
});

it('refuses a second GRN return that would exceed what was received (M1)', function () {
    $rice = ($this->stockItem)('RICE', 'kg', ['standard_cost' => '200']);
    ($this->opening)($rice, '5'); // extra stock on hand, so only the GRN cap can refuse
    $po = ($this->req)('manager', 'POST', "{$this->b}/purchase-orders", ['supplier_id' => $this->supplier,
        'items' => [['inventory_item_id' => $rice, 'quantity' => '10', 'unit_cost' => '150']]])->assertCreated()->json('data');
    ($this->req)('manager', 'POST', "{$this->b}/purchase-orders/{$po['id']}/submit")->assertOk();
    $grn = ($this->req)('manager', 'POST', "{$this->b}/purchase-orders/{$po['id']}/receipts", ['items' => [['purchase_order_item_id' => $po['items'][0]['id'], 'quantity' => '10']]])
        ->assertCreated()->json('data.id');
    $ret = fn (string $qty) => ($this->req)('manager', 'POST', "{$this->b}/supplier-returns", ['supplier_id' => $this->supplier, 'goods_receipt_id' => $grn,
        'reason' => 'Bad batch', 'items' => [['inventory_item_id' => $rice, 'quantity' => $qty]]], ($this->key)());

    $ret('6')->assertCreated();
    $ret('6')->assertStatus(422)->assertJsonPath('error.code', 'return_exceeds_received');
    $ret('4')->assertCreated();
    expect(($this->onHand)($rice))->toBe('5.000');
});

it('refuses transfers, production and supplier returns with insufficient_stock when the source store is short, leaving stock unchanged (M2)', function () {
    $cola = ($this->stockItem)('COLA', 'bottle', ['standard_cost' => '40']);
    $syrup = ($this->stockItem)('SYRUP', 'l');
    ($this->opening)($cola, '3');
    $main = ($this->store)($this->main->id);
    $kandy = ($this->store)($this->kandy->id);
    $bar = ($this->req)('manager', 'POST', "{$this->b}/inventory/locations", ['name' => 'Bar'])->assertCreated()->json('data.id');
    $before = ($this->moves)();
    $items = [['inventory_item_id' => $cola, 'quantity' => '4']];

    ($this->req)('manager', 'POST', "{$this->b}/stock/transfers", ['to_location_id' => $bar, 'items' => $items], ($this->key)())
        ->assertStatus(409)->assertJsonPath('error.code', 'insufficient_stock');
    ($this->req)('manager', 'POST', "{$this->b}/stock/transfers", ['to_branch_id' => $this->kandy->id, 'items' => $items], ($this->key)())
        ->assertStatus(409)->assertJsonPath('error.code', 'insufficient_stock');

    $prep = ($this->req)('manager', 'POST', '/recipes', $this->q + ['name' => 'Syrup', 'yield_quantity' => '1', 'output_item_id' => $syrup,
        'lines' => [['inventory_item_id' => $cola, 'quantity' => '2']]])->assertCreated()->json('data');
    ($this->req)('manager', 'POST', "/recipes/{$prep['id']}/activate", $this->q)->assertOk();
    ($this->req)('manager', 'POST', "{$this->b}/stock/production", ['recipe_id' => $prep['id'], 'quantity' => '2'], ($this->key)())
        ->assertStatus(409)->assertJsonPath('error.code', 'insufficient_stock');

    ($this->req)('manager', 'POST', "{$this->b}/supplier-returns", ['supplier_id' => $this->supplier, 'reason' => 'Damaged', 'items' => $items], ($this->key)())
        ->assertStatus(409)->assertJsonPath('error.code', 'insufficient_stock');

    expect(($this->qty)($cola, $main))->toBe('3.000')->and(($this->qty)($cola, $bar))->toBe('0.000')->and(($this->qty)($cola, $kandy))->toBe('0.000')
        ->and(($this->qty)($syrup, $main))->toBe('0.000')->and(($this->moves)())->toBe($before);
    ($this->in)(fn () => expect(($this->db)()->table('stock_transfers')->count())->toBe(0)
        ->and(($this->db)()->table('production_records')->count())->toBe(0)->and(($this->db)()->table('supplier_returns')->count())->toBe(0));

    // Exactly what is on hand still goes through.
    ($this->req)('manager', 'POST', "{$this->b}/stock/transfers", ['to_location_id' => $bar, 'items' => [['inventory_item_id' => $cola, 'quantity' => '3']]], ($this->key)())
        ->assertCreated();
    expect(($this->qty)($cola, $main))->toBe('0.000')->and(($this->qty)($cola, $bar))->toBe('3.000');
});

it('refuses to receive a transfer into a store deactivated while in transit, and the sender can still cancel (L2)', function () {
    $cola = ($this->stockItem)('COLA', 'bottle', ['standard_cost' => '40']);
    ($this->opening)($cola, '10');
    $main = ($this->store)($this->main->id);
    $kandy = ($this->req)('kandy.manager', 'POST', "/branches/{$this->kandy->id}/inventory/locations", ['name' => 'Cold room'])->assertCreated()->json('data.id');
    $t = ($this->req)('manager', 'POST', "{$this->b}/stock/transfers", ['to_branch_id' => $this->kandy->id, 'to_location_id' => $kandy, 'items' => [['inventory_item_id' => $cola, 'quantity' => '6']]], ($this->key)())
        ->assertCreated()->json('data.id');
    ($this->in)(fn () => ($this->db)()->table('inventory_locations')->where('id', $kandy)->update(['status' => 'inactive']));

    ($this->req)('kandy.manager', 'POST', "/branches/{$this->kandy->id}/stock/transfers/$t/receive")->assertStatus(409)->assertJsonPath('error.code', 'location_inactive');
    expect(($this->qty)($cola, $kandy))->toBe('0.000');
    ($this->req)('manager', 'POST', "{$this->b}/stock/transfers/$t/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
    expect(($this->qty)($cola, $main))->toBe('10.000');
});
