<?php

use App\Modules\Inventory\InventoryService;
use App\Modules\Inventory\StockMovement;
use App\Modules\Pos\Order;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Setup.php';

/** M7 deduction, ledger, reversal and failure isolation (docs/m7-spec.md + amendments). */
beforeEach(function () {
    m7Setup($this);
    $this->cola = ($this->stockItem)('COLA');
    $this->rice = ($this->stockItem)('RICE', 'kg');
    ($this->opening)($this->cola, '24');
});

it('deducts qty x link for each non-voided line once, with the order reference, and keeps the balance equal to the ledger', function () {
    ($this->link)($this->ids['teaItem'], [$this->cola => '1']);
    [$o] = ($this->paid)([($this->teaLine)(3)]);

    expect(($this->onHand)($this->cola))->toBe('21.000')->and(($this->ledgerSum)($this->cola))->toBe('21.000');
    $sale = ($this->in)(fn () => StockMovement::query()->where('movement_type', 'sale')->get());
    expect($sale)->toHaveCount(1)->and($sale[0]->reference_type)->toBe('order')->and($sale[0]->reference_id)->toBe($o['id'])
        ->and((string) $sale[0]->quantity)->toBe('-3.000');
    $hist = ($this->req)('manager', 'GET', "{$this->b}/stock/movements", ['item_id' => $this->cola])->assertOk();
    expect($hist->json('data'))->toHaveCount(2)->and($hist->json('meta.total'))->toBe(2);

    // A second applyTotals path cannot deduct again.
    $order = ($this->in)(fn () => Order::query()->find($o['id']));
    expect(($this->in)(fn () => app(InventoryService::class)->deductForOrder($order, $order->closed_by)))->toBeFalse();
    expect(($this->onHand)($this->cola))->toBe('21.000');
});

it('sums two menu items sharing one stock item, skips voided lines, unlinked items and inactive stock', function () {
    ($this->link)($this->ids['teaItem'], [$this->rice => '0.333']);
    ($this->link)($this->ids['kottuItem'], [$this->rice => '0.25', $this->cola => '1']);
    ($this->req)('manager', 'PUT', "/inventory/items/{$this->cola}", ['branch_id' => $this->main->id, 'status' => 'inactive'])->assertOk();

    // 2 × 0.333 + 2 × 0.25 = 1.166.
    ($this->paid)([($this->teaLine)(2), ($this->kottuLine)(2)]);
    expect(($this->onHand)($this->rice))->toBe('-1.166')->and(($this->onHand)($this->cola))->toBe('24.000');

    // Negative stock is allowed and shows as low.
    $item = collect(($this->req)('manager', 'GET', '/inventory/items', ['branch_id' => $this->main->id])->json('data'))->firstWhere('id', $this->rice);
    expect($item['on_hand'])->toBe('-1.166')->and($item['is_low'])->toBeTrue();
});

it('skips a voided line', function () {
    ($this->link)($this->ids['teaItem'], [$this->cola => '1']);
    $o = ($this->req)('cashier', 'POST', "{$this->b}/orders", ['order_type' => 'takeaway', 'lines' => [($this->teaLine)(2), ($this->teaLine)(5)]])->assertCreated()->json('data');
    $v = ($this->req)('manager', 'POST', "{$this->b}/orders/{$o['id']}/lines/{$o['lines'][1]['id']}/void", ['version' => $o['version'], 'reason' => 'Wrong item'])->assertOk()->json('data');
    $bill = ($this->req)('cashier', 'POST', "{$this->b}/orders/{$o['id']}/bill", ['version' => $v['version']])->assertCreated()->json('data');
    ($this->req)('cashier', 'POST', "{$this->b}/bills/{$bill['id']}/payments", ['version' => $v['version'] + 1,
        'payments' => [['method' => 'cash', 'amount' => $bill['grand_total']]]])->assertCreated();

    expect(($this->onHand)($this->cola))->toBe('22.000');
});

it('keeps totals right for two paid orders on the same stock item', function () {
    // Sequential stand-in for concurrency: the balance row is locked FOR UPDATE and written as before + qty in one transaction.
    ($this->link)($this->ids['teaItem'], [$this->cola => '1']);
    ($this->paid)([($this->teaLine)(2)]);
    ($this->paid)([($this->teaLine)(5)]);
    expect(($this->onHand)($this->cola))->toBe('17.000')->and(($this->ledgerSum)($this->cola))->toBe('17.000');
});

it('restocks a refund line only when Return to stock is ticked, referencing the refund, and never for an amount refund', function () {
    ($this->link)($this->ids['teaItem'], [$this->cola => '1']);
    [$o, $bill] = ($this->paid)([($this->teaLine)(3)]);
    $u = "{$this->b}/orders/{$o['id']}/refunds";
    $line = $bill['lines'][0]['id'];

    ($this->req)('manager', 'POST', $u, ['method' => 'cash', 'reason' => 'Spilled', 'lines' => [['bill_line_id' => $line, 'quantity' => 1]]])->assertCreated();
    expect(($this->onHand)($this->cola))->toBe('21.000');
    $r = ($this->req)('manager', 'POST', $u, ['method' => 'cash', 'reason' => 'Unopened', 'lines' => [['bill_line_id' => $line, 'quantity' => 1, 'restock' => true]]])
        ->assertCreated()->json('data.refund.id');
    expect(($this->onHand)($this->cola))->toBe('22.000');
    $rev = ($this->in)(fn () => StockMovement::query()->where('movement_type', 'sale_reversal')->get());
    expect($rev)->toHaveCount(1)->and($rev[0]->reference_type)->toBe('refund')->and($rev[0]->reference_id)->toBe($r);

    // A second partial restock of the same item gets its own row; refund qty caps it.
    ($this->req)('manager', 'POST', $u, ['method' => 'cash', 'reason' => 'Unopened', 'lines' => [['bill_line_id' => $line, 'quantity' => 1, 'restock' => true]]])->assertCreated();
    ($this->req)('manager', 'POST', $u, ['method' => 'cash', 'reason' => 'Again', 'lines' => [['bill_line_id' => $line, 'quantity' => 1, 'restock' => true]]])->assertStatus(422);
    expect(($this->onHand)($this->cola))->toBe('23.000')->and(($this->ledgerSum)($this->cola))->toBe('23.000');

    [$o2, $bill2] = ($this->paid)([($this->teaLine)(1)]);
    ($this->req)('manager', 'POST', "{$this->b}/orders/{$o2['id']}/refunds", ['method' => 'cash', 'reason' => 'Goodwill', 'amount' => '1.00'])->assertCreated();
    expect(($this->onHand)($this->cola))->toBe('22.000');
});

it('lets the payment commit when deduction throws, audits deduct_failed, and reconcile repairs it once', function () {
    ($this->link)($this->ids['teaItem'], [$this->cola => '1']);
    app()->instance(InventoryService::class, new class extends InventoryService
    {
        public function deductForOrder($order, string $userId): bool
        {
            parent::deductForOrder($order, $userId); // writes rows, then fails: the savepoint must undo them

            throw new RuntimeException('stock down');
        }
    });
    [$o] = ($this->paid)([($this->teaLine)(2)]);

    expect(($this->in)(fn () => Order::query()->find($o['id'])->status))->toBe('paid')
        ->and(($this->onHand)($this->cola))->toBe('24.000')
        ->and(($this->in)(fn () => DB::connection('tenant')->table('inventory_sale_applications')->count()))->toBe(0)
        ->and(($this->in)(fn () => DB::connection('tenant')->table('audit_logs')->where('action', 'inventory.deduct_failed')->count()))->toBe(1);

    app()->forgetInstance(InventoryService::class);
    expect(Artisan::call('rms:inventory:reconcile', ['slug' => $this->tenant->slug]))->toBe(0);
    expect(($this->onHand)($this->cola))->toBe('22.000');
    Artisan::call('rms:inventory:reconcile', ['slug' => $this->tenant->slug]);
    expect(($this->onHand)($this->cola))->toBe('22.000');
});
