<?php

use App\Modules\Inventory\InventoryService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../M7/Setup.php';

/** M11c suppliers and purchasing (docs/m11-spec.md decisions 5 + 8, §c; spec §6.11). */
beforeEach(function () {
    m7Setup($this);
    $this->db = fn () => DB::connection('tenant');
    $this->cola = ($this->stockItem)('COLA');
    $this->rice = ($this->stockItem)('RICE', 'kg', ['standard_cost' => '200']);
    $this->pack = ($this->unitId)('pack');
    ($this->req)('manager', 'PUT', "/inventory/items/{$this->cola}/units", ['branch_id' => $this->main->id, 'units' => [['unit_id' => $this->pack, 'factor_to_base' => '6']]])->assertOk();
    $this->supplier = fn (string $code, array $extra = []) => ($this->req)('manager', 'POST', '/suppliers', $extra + ['branch_id' => $this->main->id,
        'supplier_code' => $code, 'name' => "Supplier $code", 'payment_terms_days' => 30])->assertCreated()->json('data.id');
    $this->acme = ($this->supplier)('ACME');
    /** Draft PO as manager: 10 packs of cola at 600/pack (+ 120 tax) and 5 kg rice at 180/kg. */
    $this->po = fn (?string $supplier = null, ?array $items = null) => ($this->req)('manager', 'POST', "{$this->b}/purchase-orders", ['supplier_id' => $supplier ?? $this->acme,
        'items' => $items ?? [['inventory_item_id' => $this->cola, 'quantity' => '10', 'unit_id' => $this->pack, 'unit_cost' => '600', 'tax_amount' => '120'],
            ['inventory_item_id' => $this->rice, 'quantity' => '5', 'unit_cost' => '180']]])->assertCreated()->json('data');
    $this->act = fn (string $po, string $action, array $body = [], string $who = 'manager') => ($this->req)($who, 'POST', "{$this->b}/purchase-orders/$po/$action", $body);
    $this->placed = function () {
        $po = ($this->po)();
        ($this->act)($po['id'], 'submit')->assertOk()->assertJsonPath('data.status', 'approved');

        return ($this->req)('manager', 'GET', "{$this->b}/purchase-orders/{$po['id']}")->json('data');
    };
    $this->line = fn (array $po, string $item) => collect($po['items'])->firstWhere('inventory_item_id', $item)['id'];
    $this->key = fn () => ['Idempotency-Key' => (string) Str::uuid()];
    $this->audits = fn (string $action) => ($this->in)(fn () => ($this->db)()->table('audit_logs')->where('action', $action)->count());
    $this->dropPerm = fn (string $code) => ($this->in)(fn () => ($this->db)()->table('role_permissions')
        ->whereIn('role_id', ($this->db)()->table('roles')->where('name', 'Manager')->select('id'))
        ->whereIn('permission_id', ($this->db)()->table('permissions')->where('permission_code', $code)->select('id'))->delete());
});

it('manages suppliers with unique codes, business-wide, behind purchasing permissions', function () {
    ($this->req)('manager', 'POST', '/suppliers', ['branch_id' => $this->main->id, 'supplier_code' => 'acme', 'name' => 'Dup'])
        ->assertStatus(409)->assertJsonPath('error.code', 'supplier_code_taken');
    ($this->req)('manager', 'PATCH', "/suppliers/{$this->acme}", ['branch_id' => $this->main->id, 'phone' => '0771234567', 'status' => 'inactive'])
        ->assertOk()->assertJsonPath('data.phone', '0771234567')->assertJsonPath('data.status', 'inactive');
    expect(($this->req)('kandy.manager', 'GET', '/suppliers', ['branch_id' => $this->kandy->id])->json('data.0.supplier_code'))->toBe('ACME');
    ($this->req)('manager', 'POST', "{$this->b}/purchase-orders", ['supplier_id' => $this->acme, 'items' => [['inventory_item_id' => $this->rice, 'quantity' => '1', 'unit_cost' => '1']]])
        ->assertStatus(409)->assertJsonPath('error.code', 'supplier_inactive');
    ($this->req)('cashier', 'GET', '/suppliers', ['branch_id' => $this->main->id])->assertStatus(403);
    ($this->req)('kitchen', 'GET', "{$this->b}/purchase-orders")->assertStatus(403);
    ($this->req)('kandy.manager', 'GET', "{$this->b}/purchase-orders")->assertStatus(403);
    expect(($this->audits)('created'))->toBeGreaterThan(0);
});

it('prices a PO in entry units, never moves stock, and edits only while draft', function () {
    $po = ($this->po)();
    expect($po['status'])->toBe('draft')->and($po['po_number'])->toBe('PO-000001')
        ->and($po['subtotal'])->toBe('6900.00')->and($po['tax_total'])->toBe('120.00')->and($po['total'])->toBe('7020.00');
    $cola = collect($po['items'])->firstWhere('inventory_item_id', $this->cola);
    expect($cola['base_quantity'])->toBe('60.000')->and($cola['unit'])->toBe('pack')->and($cola['remaining_base_quantity'])->toBe('60.000');

    ($this->req)('manager', 'PUT', "{$this->b}/purchase-orders/{$po['id']}", ['items' => [['inventory_item_id' => $this->rice, 'quantity' => '2', 'unit_cost' => '150']]])
        ->assertOk()->assertJsonPath('data.total', '300.00')->assertJsonCount(1, 'data.items');
    ($this->req)('manager', 'PUT', "{$this->b}/purchase-orders/{$po['id']}", ['items' => [['inventory_item_id' => $this->rice, 'quantity' => '2', 'unit_id' => ($this->unitId)('bottle'), 'unit_cost' => '1']]])
        ->assertStatus(422)->assertJsonPath('error.code', 'unit_not_allowed');
    ($this->act)($po['id'], 'submit')->assertOk();
    ($this->req)('manager', 'PUT', "{$this->b}/purchase-orders/{$po['id']}", ['note' => 'x'])->assertStatus(409)->assertJsonPath('error.code', 'po_not_editable');
    expect(($this->onHand)($this->rice))->toBe('0.000')
        ->and(($this->in)(fn () => ($this->db)()->table('stock_movements')->count()))->toBe(0);
});

it('needs purchasing.approve above the branch threshold (decision 8); below it manage places the order', function () {
    ($this->dropPerm)('purchasing.approve');
    ($this->req)('owner', 'PATCH', "/branches/{$this->main->id}", ['po_approval_threshold' => '1000'])->assertOk();

    $small = ($this->po)(null, [['inventory_item_id' => $this->rice, 'quantity' => '5', 'unit_cost' => '200']]); // 1000.00, at the limit
    ($this->act)($small['id'], 'submit')->assertOk()->assertJsonPath('data.status', 'approved');

    $big = ($this->po)();
    ($this->act)($big['id'], 'submit')->assertOk()->assertJsonPath('data.status', 'submitted');
    ($this->act)($big['id'], 'receipts', ['items' => [['purchase_order_item_id' => ($this->line)($big, $this->rice), 'quantity' => '1']]], 'manager')
        ->assertStatus(409)->assertJsonPath('error.code', 'po_not_receivable');
    ($this->act)($big['id'], 'approve')->assertStatus(403);
    ($this->act)($big['id'], 'reject', ['note' => 'Too much rice'], 'owner')->assertOk()->assertJsonPath('data.status', 'draft')->assertJsonPath('data.rejection_note', 'Too much rice');
    ($this->act)($big['id'], 'submit')->assertOk()->assertJsonPath('data.status', 'submitted');
    ($this->act)($big['id'], 'approve', [], 'owner')->assertOk()->assertJsonPath('data.status', 'approved');
    ($this->act)($big['id'], 'approve', [], 'owner')->assertStatus(409)->assertJsonPath('error.code', 'po_not_submitted');
    // Owner holds purchasing.approve, so its own submit above the limit is placed at once.
    $own = ($this->req)('owner', 'POST', "{$this->b}/purchase-orders", ['supplier_id' => $this->acme, 'items' => [['inventory_item_id' => $this->rice, 'quantity' => '50', 'unit_cost' => '200']]])->json('data.id');
    ($this->act)($own, 'submit', [], 'owner')->assertOk()->assertJsonPath('data.status', 'approved');
    expect(($this->audits)('purchasing.po_submitted'))->toBe(2)->and(($this->audits)('purchasing.po_rejected'))->toBe(1);
});

it('receives goods in parts into the PO store, refuses over-receipt, and records purchase cost', function () {
    $bar = ($this->req)('manager', 'POST', "{$this->b}/inventory/locations", ['name' => 'Bar store'])->json('data.id');
    $po = ($this->req)('manager', 'POST', "{$this->b}/purchase-orders", ['supplier_id' => $this->acme, 'location_id' => $bar,
        'items' => [['inventory_item_id' => $this->cola, 'quantity' => '10', 'unit_id' => $this->pack, 'unit_cost' => '600'],
            ['inventory_item_id' => $this->rice, 'quantity' => '5', 'unit_cost' => '180']]])->json('data');
    ($this->act)($po['id'], 'submit')->assertOk();
    $colaLine = ($this->line)($po, $this->cola);
    $riceLine = ($this->line)($po, $this->rice);

    // 4 packs at the PO cost, plus 30 bottles entered in the base unit (no cost given → PO cost per bottle = 100).
    $grn = ($this->req)('manager', 'POST', "{$this->b}/purchase-orders/{$po['id']}/receipts", ['supplier_reference' => 'DN-77',
        'items' => [['purchase_order_item_id' => $colaLine, 'quantity' => '4']]], ($this->key)())->assertCreated()->json('data');
    expect($grn['receipt_number'])->toBe('GRN-000001')->and($grn['total'])->toBe('2400.00')->and($grn['items'][0]['base_quantity'])->toBe('24.000')
        ->and($grn['items'][0]['base_unit_cost'])->toBe('100.0000');
    ($this->req)('manager', 'POST', "{$this->b}/purchase-orders/{$po['id']}/receipts", ['items' => [['purchase_order_item_id' => $colaLine, 'quantity' => '30',
        'unit_id' => ($this->unitId)('bottle')]]], ($this->key)())->assertCreated()->assertJsonPath('data.items.0.unit_cost', '100.0000');
    ($this->req)('manager', 'POST', "{$this->b}/purchase-orders/{$po['id']}/receipts", ['items' => [['purchase_order_item_id' => $colaLine, 'quantity' => '7',
        'unit_id' => ($this->unitId)('bottle')]]], ($this->key)())->assertStatus(422)->assertJsonPath('error.code', 'over_receipt');
    expect(($this->req)('manager', 'GET', "{$this->b}/purchase-orders/{$po['id']}")->json('data.status'))->toBe('partially_received');
    ($this->act)($po['id'], 'cancel')->assertStatus(409)->assertJsonPath('error.code', 'po_not_cancellable');

    // Rice at a different price than ordered: 5 kg at 190.
    ($this->req)('manager', 'POST', "{$this->b}/purchase-orders/{$po['id']}/receipts", ['items' => [['purchase_order_item_id' => $riceLine, 'quantity' => '5', 'unit_cost' => '190'],
        ['purchase_order_item_id' => $colaLine, 'quantity' => '6', 'unit_id' => ($this->unitId)('bottle')]]], ($this->key)())->assertCreated();
    expect(($this->req)('manager', 'GET', "{$this->b}/purchase-orders/{$po['id']}")->json('data.status'))->toBe('received');

    ($this->in)(function () use ($bar) {
        $db = ($this->db)();
        expect($db->table('stock_movements')->where('movement_type', 'purchase')->where('location_id', $bar)->count())->toBe(4)
            ->and(InventoryService::qty($db->table('stock_balances')->where('location_id', $bar)->where('inventory_item_id', $this->cola)->value('quantity_on_hand'))->__toString())->toBe('60.000')
            ->and((string) $db->table('inventory_items')->where('id', $this->rice)->value('standard_cost'))->toBe('190.0000')
            ->and((string) $db->table('inventory_items')->where('id', $this->cola)->value('standard_cost'))->toBe('100.0000')
            ->and($db->table('purchase_cost_history')->count())->toBe(4);
    });
    expect(($this->onHand)($this->rice))->toBe('5.000')->and(($this->audits)('purchasing.goods_received'))->toBe(3);
    ($this->req)('kitchen', 'POST', "{$this->b}/purchase-orders/{$po['id']}/receipts", ['items' => [['purchase_order_item_id' => $riceLine, 'quantity' => '1']]])->assertStatus(403);
    expect(($this->req)('manager', 'GET', "{$this->b}/goods-receipts", ['purchase_order_id' => $po['id']])->json('meta.pagination.total'))->toBe(3);
});

it('records supplier invoices, reconciles them with receipts, and takes payments up to the balance', function () {
    $po = ($this->placed)();
    ($this->req)('manager', 'POST', "{$this->b}/purchase-orders/{$po['id']}/receipts", ['items' => [['purchase_order_item_id' => ($this->line)($po, $this->rice), 'quantity' => '5']]], ($this->key)())->assertCreated();
    $inv = ($this->req)('manager', 'POST', "{$this->b}/supplier-invoices", ['supplier_id' => $this->acme, 'purchase_order_id' => $po['id'], 'invoice_number' => 'INV-9',
        'invoice_date' => '2026-12-01', 'subtotal' => '950', 'tax_total' => '50'])->assertCreated()->json('data');
    expect($inv['due_date'])->toBe('2026-12-31')->and($inv['total'])->toBe('1000.00')->and($inv['status'])->toBe('unpaid')
        ->and($inv['reconciliation'])->toBe(['received_value' => '900.00', 'returned_value' => '0.00', 'net_received_value' => '900.00', 'difference' => '50.00']);
    ($this->req)('manager', 'POST', "{$this->b}/supplier-invoices", ['supplier_id' => $this->acme, 'invoice_number' => 'inv-9', 'subtotal' => '1'])
        ->assertStatus(409)->assertJsonPath('error.code', 'invoice_number_taken');
    $other = ($this->supplier)('OTHER');
    ($this->req)('manager', 'POST', "{$this->b}/supplier-invoices", ['supplier_id' => $other, 'purchase_order_id' => $po['id'], 'invoice_number' => 'X', 'subtotal' => '1'])
        ->assertStatus(422)->assertJsonPath('error.code', 'po_supplier_mismatch');

    $pay = fn (string $amount) => ($this->req)('manager', 'POST', "{$this->b}/supplier-invoices/{$inv['id']}/payments", ['amount' => $amount, 'payment_method' => 'bank_transfer', 'reference' => 'TT1'], ($this->key)());
    $pay('400')->assertCreated()->assertJsonPath('data.status', 'partially_paid')->assertJsonPath('data.balance', '600.00');
    $pay('600.01')->assertStatus(422)->assertJsonPath('error.code', 'payment_exceeds_balance');
    ($this->req)('manager', 'POST', "{$this->b}/supplier-invoices/{$inv['id']}/cancel")->assertStatus(409)->assertJsonPath('error.code', 'invoice_has_payments');
    $pay('600')->assertCreated()->assertJsonPath('data.status', 'paid')->assertJsonPath('data.balance', '0.00')->assertJsonCount(2, 'data.payments');
    $pay('1')->assertStatus(409)->assertJsonPath('error.code', 'invoice_not_payable');
    ($this->dropPerm)('purchasing.pay');
    ($this->req)('manager', 'POST', "{$this->b}/supplier-invoices/{$inv['id']}/payments", ['amount' => '1', 'payment_method' => 'cash'])->assertStatus(403);

    $draft = ($this->req)('manager', 'POST', "{$this->b}/supplier-invoices", ['supplier_id' => $this->acme, 'invoice_number' => 'INV-10', 'subtotal' => '10', 'invoice_date' => '2026-11-01'])->json('data.id');
    expect(($this->req)('manager', 'GET', "{$this->b}/supplier-invoices", ['overdue' => 1])->json('data.*.id'))->toBe([$draft]);
    ($this->req)('manager', 'POST', "{$this->b}/supplier-invoices/$draft/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
    ($this->req)('manager', 'POST', "{$this->b}/supplier-invoices", ['supplier_id' => $this->acme, 'invoice_number' => 'INV-10', 'subtotal' => '10'])->assertCreated();
    expect(($this->req)('manager', 'GET', "/suppliers/{$this->acme}", ['branch_id' => $this->main->id])->json('data.balance_due'))->toBe('10.00');
});

it('returns goods to the supplier against a GRN, capped at what was received', function () {
    $po = ($this->placed)();
    $grn = ($this->req)('manager', 'POST', "{$this->b}/purchase-orders/{$po['id']}/receipts", ['items' => [['purchase_order_item_id' => ($this->line)($po, $this->cola), 'quantity' => '2']]], ($this->key)())->json('data');
    $ret = fn (array $items, ?string $grnId = null) => ($this->req)('manager', 'POST', "{$this->b}/supplier-returns", ['supplier_id' => $this->acme, 'goods_receipt_id' => $grnId,
        'reason' => 'Damaged bottles', 'items' => $items], ($this->key)());
    $ret([['inventory_item_id' => $this->cola, 'quantity' => '1', 'unit_id' => $this->pack]], $grn['id'])->assertCreated()
        ->assertJsonPath('data.return_number', 'RTN-000001')->assertJsonPath('data.total', '600.00')->assertJsonPath('data.items.0.base_quantity', '6.000');
    $ret([['inventory_item_id' => $this->cola, 'quantity' => '7']], $grn['id'])->assertStatus(422)->assertJsonPath('error.code', 'return_exceeds_received');
    $ret([['inventory_item_id' => $this->rice, 'quantity' => '1']], $grn['id'])->assertStatus(422)->assertJsonPath('error.code', 'item_not_on_grn');
    // Without a GRN: last purchase cost from this supplier (cola 100). Rice has no stock, so it is refused (M11 review M2).
    $ret([['inventory_item_id' => $this->cola, 'quantity' => '1'], ['inventory_item_id' => $this->rice, 'quantity' => '0.5']])->assertStatus(409)->assertJsonPath('error.code', 'insufficient_stock');
    $ret([['inventory_item_id' => $this->cola, 'quantity' => '1']])->assertCreated()->assertJsonPath('data.total', '100.00');
    expect(($this->onHand)($this->cola))->toBe('5.000')->and(($this->onHand)($this->rice))->toBe('0.000')
        ->and(($this->in)(fn () => ($this->db)()->table('stock_movements')->where('movement_type', 'purchase_return')->count()))->toBe(2)
        ->and(($this->audits)('purchasing.goods_returned'))->toBe(2);

    $inv = ($this->req)('manager', 'POST', "{$this->b}/supplier-invoices", ['supplier_id' => $this->acme, 'purchase_order_id' => $po['id'], 'invoice_number' => 'A1', 'subtotal' => '600'])->json('data');
    expect($inv['reconciliation'])->toBe(['received_value' => '1200.00', 'returned_value' => '600.00', 'net_received_value' => '600.00', 'difference' => '0.00']);
});

it('keeps cost history per item and compares suppliers', function () {
    $best = ($this->supplier)('BEST');
    foreach ([[$this->acme, '200'], [$best, '170'], [$this->acme, '210']] as [$sup, $cost]) {
        $po = ($this->po)($sup, [['inventory_item_id' => $this->rice, 'quantity' => '10', 'unit_cost' => $cost]]);
        ($this->act)($po['id'], 'submit')->assertOk();
        ($this->req)('manager', 'POST', "{$this->b}/purchase-orders/{$po['id']}/receipts", ['items' => [['purchase_order_item_id' => $po['items'][0]['id'], 'quantity' => '10']]], ($this->key)())->assertCreated();
    }
    $d = ($this->req)('manager', 'GET', "/inventory/items/{$this->rice}/purchase-costs", ['branch_id' => $this->main->id])->assertOk()->json('data');
    expect($d['history'])->toHaveCount(3)->and($d['standard_cost'])->toBe('210.0000')
        ->and(collect($d['suppliers'])->map(fn ($s) => [$s['supplier_name'], $s['last_unit_cost'], $s['min_unit_cost'], $s['avg_unit_cost'], $s['receipts']])->all())
        ->toBe([['Supplier BEST', '170.0000', '170.0000', '170.0000', 1], ['Supplier ACME', '210.0000', '200.0000', '205.0000', 2]]);
    ($this->req)('kandy.manager', 'GET', "/inventory/items/{$this->rice}/purchase-costs", ['branch_id' => $this->main->id])->assertStatus(403);
});
