<?php

use App\Modules\Inventory\InventoryService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../M7/Setup.php';

/** M11 end QA (docs/m11-spec.md): edge cases left open after M11c/d. */
beforeEach(function () {
    m7Setup($this);
    $this->db = fn () => DB::connection('tenant');
    $this->k = "/branches/{$this->kandy->id}";
    $this->q = ['branch_id' => $this->main->id];
    $this->key = fn () => ['Idempotency-Key' => (string) Str::uuid()];
    $this->store = fn (string $branchId) => ($this->in)(fn () => InventoryService::defaultLocationId($this->biz, $branchId));
    $this->bal = fn (string $item, string $location) => ($this->in)(function () use ($item, $location) {
        $r = ($this->db)()->table('stock_balances')->where('inventory_item_id', $item)->where('location_id', $location)->first();

        return [(string) ($r->quantity_on_hand ?? '0.000'), $r?->avg_unit_cost === null ? null : (string) $r->avg_unit_cost];
    });
    $this->supplier = ($this->req)('manager', 'POST', '/suppliers', $this->q + ['supplier_code' => 'ACME', 'name' => 'Acme'])->assertCreated()->json('data.id');
    $this->po = fn (string $item, string $qty = '10', string $cost = '100') => ($this->req)('manager', 'POST', "{$this->b}/purchase-orders", ['supplier_id' => $this->supplier,
        'items' => [['inventory_item_id' => $item, 'quantity' => $qty, 'unit_cost' => $cost]]])->assertCreated()->json('data');
    $this->act = fn (string $po, string $action, array $body = [], string $who = 'manager') => ($this->req)($who, 'POST', "{$this->b}/purchase-orders/$po/$action", $body);
    $this->dropPerms = fn (array $codes) => ($this->in)(fn () => ($this->db)()->table('role_permissions')
        ->whereIn('role_id', ($this->db)()->table('roles')->where('name', 'Manager')->select('id'))
        ->whereIn('permission_id', ($this->db)()->table('permissions')->whereIn('permission_code', $codes)->select('id'))->delete());
    $this->moves = fn (string $ref, string $type) => ($this->in)(fn () => ($this->db)()->table('stock_movements')->where('reference_id', $ref)->where('movement_type', $type)->count());
});

it('sends an inter-branch transfer and receives it: source drops on send, destination rises on receive, ledger balances', function () {
    $cola = ($this->stockItem)('COLA', 'bottle', ['standard_cost' => '40']);
    ($this->opening)($cola, '10');
    $main = ($this->store)($this->main->id);
    $kandy = ($this->store)($this->kandy->id);

    $t = ($this->req)('manager', 'POST', "{$this->b}/stock/transfers", ['to_branch_id' => $this->kandy->id, 'items' => [['inventory_item_id' => $cola, 'quantity' => '6']]], ($this->key)())
        ->assertCreated()->assertJsonPath('data.status', 'in_transit')->assertJsonPath('data.is_internal', false)->json('data');
    expect(($this->bal)($cola, $main)[0])->toBe('4.000')->and(($this->bal)($cola, $kandy)[0])->toBe('0.000')
        ->and(($this->moves)($t['id'], 'transfer_out'))->toBe(1)->and(($this->moves)($t['id'], 'transfer_in'))->toBe(0);
    ($this->req)('kandy.manager', 'GET', "{$this->k}/stock/transfers/{$t['id']}")->assertOk();

    ($this->req)('kandy.manager', 'POST', "{$this->k}/stock/transfers/{$t['id']}/receive")->assertOk()->assertJsonPath('data.status', 'received');
    expect(($this->bal)($cola, $kandy))->toBe(['6.000', '40.0000'])->and(($this->bal)($cola, $main)[0])->toBe('4.000')
        ->and(($this->ledgerSum)($cola))->toBe('4.000')->and(($this->onHand)($cola, $this->kandy->id))->toBe('6.000')->and(($this->moves)($t['id'], 'transfer_in'))->toBe(1);
    ($this->req)('kandy.manager', 'POST', "{$this->k}/stock/transfers/{$t['id']}/cancel")->assertStatus(404);
    ($this->req)('manager', 'POST', "{$this->b}/stock/transfers/{$t['id']}/cancel")->assertStatus(409)->assertJsonPath('error.code', 'transfer_not_in_transit');
});

it('cancels an in-transit transfer: stock returns to the source, nothing reaches the destination, and it can no longer be received', function () {
    $cola = ($this->stockItem)('COLA', 'bottle', ['standard_cost' => '40']);
    ($this->opening)($cola, '10');
    $main = ($this->store)($this->main->id);
    $kandy = ($this->store)($this->kandy->id);
    $t = ($this->req)('manager', 'POST', "{$this->b}/stock/transfers", ['to_branch_id' => $this->kandy->id, 'items' => [['inventory_item_id' => $cola, 'quantity' => '6']]])
        ->assertCreated()->json('data');

    ($this->req)('manager', 'POST', "{$this->b}/stock/transfers/{$t['id']}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
    expect(($this->bal)($cola, $main))->toBe(['10.000', '40.0000'])->and(($this->bal)($cola, $kandy)[0])->toBe('0.000')
        ->and(($this->ledgerSum)($cola))->toBe('10.000')->and(($this->onHand)($cola, $this->kandy->id))->toBe('0.000')->and(($this->moves)($t['id'], 'transfer_in'))->toBe(1);
    ($this->req)('kandy.manager', 'POST', "{$this->k}/stock/transfers/{$t['id']}/receive")->assertStatus(409)->assertJsonPath('error.code', 'transfer_not_in_transit');
    ($this->req)('manager', 'POST', "{$this->b}/stock/transfers/{$t['id']}/cancel")->assertStatus(409);
    ($this->in)(fn () => expect(($this->db)()->table('audit_logs')->where('action', 'inventory.transfer_cancelled')->count())->toBe(1));
});

it('receives a GRN into a negative balance: the receipt cost becomes the new average (prior negative stock carries no weight)', function () {
    $rice = ($this->stockItem)('RICE', 'kg', ['standard_cost' => '200']);
    $main = ($this->store)($this->main->id);
    ($this->req)('manager', 'POST', "{$this->b}/stock/adjustments", ['reason' => 'Oversold', 'items' => [['inventory_item_id' => $rice, 'delta' => '-5']]])->assertCreated();
    expect(($this->bal)($rice, $main)[0])->toBe('-5.000');

    $po = ($this->po)($rice, '10', '180');
    ($this->act)($po['id'], 'submit')->assertOk()->assertJsonPath('data.status', 'approved');
    ($this->act)($po['id'], 'receipts', ['items' => [['purchase_order_item_id' => $po['items'][0]['id'], 'quantity' => '10']]])->assertCreated();
    expect(($this->bal)($rice, $main))->toBe(['5.000', '180.0000']);

    // A second receipt now weights against the positive balance again: (5×180 + 5×240) / 10 = 210.
    $po2 = ($this->po)($rice, '5', '240');
    ($this->act)($po2['id'], 'submit')->assertOk();
    ($this->act)($po2['id'], 'receipts', ['items' => [['purchase_order_item_id' => $po2['items'][0]['id'], 'quantity' => '5']]])->assertCreated();
    expect(($this->bal)($rice, $main))->toBe(['10.000', '210.0000']);
});

it('approves, rejects and cancels POs through their states, and guards invoices on cancelled POs', function () {
    $rice = ($this->stockItem)('RICE', 'kg', ['standard_cost' => '200']);
    ($this->dropPerms)(['purchasing.approve']);
    ($this->req)('owner', 'PATCH', "/branches/{$this->main->id}", ['po_approval_threshold' => '500'])->assertOk();

    $draft = ($this->po)($rice);
    ($this->act)($draft['id'], 'approve', [], 'owner')->assertStatus(409)->assertJsonPath('error.code', 'po_not_submitted');
    ($this->act)($draft['id'], 'reject', ['note' => 'Not needed'], 'owner')->assertStatus(409)->assertJsonPath('error.code', 'po_not_submitted');
    ($this->act)($draft['id'], 'reject', ['note' => 'Not needed'])->assertStatus(403);
    ($this->act)($draft['id'], 'cancel')->assertOk()->assertJsonPath('data.status', 'cancelled');
    ($this->act)($draft['id'], 'cancel')->assertStatus(409)->assertJsonPath('error.code', 'po_not_cancellable');
    ($this->act)($draft['id'], 'submit')->assertStatus(409);

    $sub = ($this->po)($rice);
    ($this->act)($sub['id'], 'submit')->assertOk()->assertJsonPath('data.status', 'submitted');
    ($this->act)($sub['id'], 'cancel')->assertOk()->assertJsonPath('data.status', 'cancelled');
    ($this->act)($sub['id'], 'approve', [], 'owner')->assertStatus(409)->assertJsonPath('error.code', 'po_not_submitted');

    $app = ($this->po)($rice);
    ($this->act)($app['id'], 'submit')->assertOk();
    ($this->act)($app['id'], 'approve', [], 'owner')->assertOk()->assertJsonPath('data.status', 'approved');
    ($this->act)($app['id'], 'cancel')->assertOk()->assertJsonPath('data.status', 'cancelled');
    ($this->act)($app['id'], 'receipts', ['items' => [['purchase_order_item_id' => $app['items'][0]['id'], 'quantity' => '1']]])
        ->assertStatus(409)->assertJsonPath('error.code', 'po_not_receivable');
    expect(($this->onHand)($rice))->toBe('0.000');

    ($this->req)('manager', 'POST', "{$this->b}/supplier-invoices", ['supplier_id' => $this->supplier, 'purchase_order_id' => $app['id'], 'invoice_number' => 'C1', 'subtotal' => '10'])
        ->assertStatus(409)->assertJsonPath('error.code', 'po_cancelled');
    $inv = ($this->req)('manager', 'POST', "{$this->b}/supplier-invoices", ['supplier_id' => $this->supplier, 'invoice_number' => 'C2', 'subtotal' => '10'])->assertCreated()->json('data.id');
    ($this->req)('manager', 'POST', "{$this->b}/supplier-invoices/$inv/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
    ($this->req)('manager', 'POST', "{$this->b}/supplier-invoices/$inv/cancel")->assertStatus(409);
    ($this->req)('owner', 'POST', "{$this->b}/supplier-invoices/$inv/payments", ['amount' => '1', 'payment_method' => 'cash'], ($this->key)())
        ->assertStatus(409)->assertJsonPath('error.code', 'invoice_not_payable');
    ($this->in)(fn () => expect(($this->db)()->table('audit_logs')->where('action', 'purchasing.po_cancelled')->count())->toBe(3));
});

it('returns goods without a GRN at the last supplier cost, else standard cost, and moves stock out of the store', function () {
    $rice = ($this->stockItem)('RICE', 'kg', ['standard_cost' => '200']);
    $oil = ($this->stockItem)('OIL', 'l', ['standard_cost' => '800']);
    ($this->opening)($oil, '3');
    $po = ($this->po)($rice, '10', '150');
    ($this->act)($po['id'], 'submit')->assertOk();
    ($this->act)($po['id'], 'receipts', ['items' => [['purchase_order_item_id' => $po['items'][0]['id'], 'quantity' => '10']]])->assertCreated();

    $r = ($this->req)('manager', 'POST', "{$this->b}/supplier-returns", ['supplier_id' => $this->supplier, 'reason' => 'Bad batch',
        'items' => [['inventory_item_id' => $rice, 'quantity' => '2'], ['inventory_item_id' => $oil, 'quantity' => '1']]], ($this->key)())
        ->assertCreated()->assertJsonPath('data.goods_receipt_id', null)->json('data');
    expect($r['total'])->toBe('1100.00') // 2×150 + 1×800
        ->and(($this->onHand)($rice))->toBe('8.000')->and(($this->onHand)($oil))->toBe('2.000')
        ->and(($this->moves)($r['id'], 'purchase_return'))->toBe(2);
    ($this->req)('manager', 'POST', "{$this->b}/supplier-returns", ['supplier_id' => $this->supplier, 'reason' => 'x', 'items' => []])->assertStatus(422);
    ($this->req)('cashier', 'POST', "{$this->b}/supplier-returns", ['supplier_id' => $this->supplier, 'reason' => 'x', 'items' => [['inventory_item_id' => $oil, 'quantity' => '1']]])->assertStatus(403);
});

it('refuses write routes with 403 to a user without inventory.transfer / inventory.production and with only purchasing.view', function () {
    $rice = ($this->stockItem)('RICE', 'kg', ['standard_cost' => '200']);
    ($this->opening)($rice, '10');
    $po = ($this->po)($rice);
    $inv = ($this->req)('manager', 'POST', "{$this->b}/supplier-invoices", ['supplier_id' => $this->supplier, 'invoice_number' => 'P1', 'subtotal' => '10'])->json('data.id');
    $t = ($this->req)('manager', 'POST', "{$this->b}/stock/transfers", ['to_branch_id' => $this->kandy->id, 'items' => [['inventory_item_id' => $rice, 'quantity' => '1']]])->json('data.id');
    ($this->dropPerms)(['inventory.transfer', 'inventory.production', 'purchasing.manage', 'purchasing.approve', 'purchasing.receive', 'purchasing.pay']);
    $id = (string) Str::uuid7();
    $item = [['inventory_item_id' => $rice, 'quantity' => '1']];

    foreach ([
        ["{$this->b}/stock/transfers", ['to_branch_id' => $this->kandy->id, 'items' => $item]],
        ["{$this->b}/stock/transfers/$t/cancel", []],
        ["{$this->b}/stock/transfers/$t/receive", []],
        ["{$this->b}/stock/production", ['recipe_id' => $id, 'quantity' => '1']],
        ['/suppliers', $this->q + ['supplier_code' => 'NEW', 'name' => 'New']],
        ["{$this->b}/purchase-orders", ['supplier_id' => $this->supplier, 'items' => [['inventory_item_id' => $rice, 'quantity' => '1', 'unit_cost' => '1']]]],
        ["{$this->b}/purchase-orders/{$po['id']}/submit", []],
        ["{$this->b}/purchase-orders/{$po['id']}/approve", []],
        ["{$this->b}/purchase-orders/{$po['id']}/reject", ['note' => 'Not needed']],
        ["{$this->b}/purchase-orders/{$po['id']}/cancel", []],
        ["{$this->b}/purchase-orders/{$po['id']}/receipts", ['items' => []]],
        ["{$this->b}/supplier-invoices", ['supplier_id' => $this->supplier, 'invoice_number' => 'P2', 'subtotal' => '1']],
        ["{$this->b}/supplier-invoices/$inv/payments", ['amount' => '1', 'payment_method' => 'cash']],
        ["{$this->b}/supplier-invoices/$inv/cancel", []],
        ["{$this->b}/supplier-returns", ['supplier_id' => $this->supplier, 'reason' => 'x', 'items' => $item]],
    ] as [$uri, $body]) {
        expect(($this->req)('manager', 'POST', $uri, $body)->status())->toBe(403, "POST $uri");
    }
    ($this->req)('manager', 'PATCH', "/suppliers/{$this->supplier}", $this->q + ['name' => 'Renamed'])->assertStatus(403);
    ($this->req)('manager', 'PUT', "{$this->b}/purchase-orders/{$po['id']}", ['items' => $item])->assertStatus(403);

    // Read routes stay open with purchasing.view + inventory.view.
    ($this->req)('manager', 'GET', "{$this->b}/purchase-orders")->assertOk();
    ($this->req)('manager', 'GET', "{$this->b}/supplier-invoices/$inv")->assertOk();
    ($this->req)('manager', 'GET', "{$this->b}/stock/transfers")->assertOk();
    ($this->req)('manager', 'GET', "{$this->b}/stock/production")->assertOk();
    expect(($this->onHand)($rice))->toBe('9.000');
});
