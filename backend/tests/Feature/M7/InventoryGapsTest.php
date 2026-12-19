<?php

use App\Modules\Inventory\InventoryService;
use App\Modules\Inventory\StockMovement;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Setup.php';

/** M7 QA gap tests (milestone-end review): locking, refund caps, failure paths. */
beforeEach(function () {
    m7Setup($this);
    $this->cola = ($this->stockItem)('COLA');
    ($this->opening)($this->cola, '24');
    ($this->link)($this->ids['teaItem'], [$this->cola => '1']);
});

it('holds the balance row FOR UPDATE during deduction so a parallel payment must wait', function () {
    // Two real PHP workers cannot run inside one Pest process; instead prove the lock a second payment would wait on.
    // A second DB connection tries the same row with NOWAIT while the first payment's transaction is still open.
    $seen = new ArrayObject;
    app()->instance(InventoryService::class, new class($seen, $this->cola) extends InventoryService
    {
        public function __construct(private ArrayObject $seen, private string $item) {}

        public function deductForOrder($order, string $userId): bool
        {
            $done = parent::deductForOrder($order, $userId);
            config(['database.connections.tenant_probe' => config('database.connections.tenant')]);
            $probe = DB::connection('tenant_probe');
            try {
                $probe->select('SELECT 1 FROM stock_balances WHERE inventory_item_id = ? FOR UPDATE NOWAIT', [$this->item]);
                $this->seen['locked'] = false;
            } catch (QueryException $e) {
                $this->seen['locked'] = str_contains($e->getMessage(), '55P03');
            } finally {
                DB::purge('tenant_probe');
            }

            return $done;
        }
    });
    ($this->paid)([($this->teaLine)(2)]);
    app()->forgetInstance(InventoryService::class);
    ($this->paid)([($this->teaLine)(5)]);

    expect($seen['locked'] ?? null)->toBeTrue()
        ->and(($this->onHand)($this->cola))->toBe('17.000')->and(($this->ledgerSum)($this->cola))->toBe('17.000');
});

it('restocks a second partial refund of the same item in its own row', function () {
    [$o, $bill] = ($this->paid)([($this->teaLine)(3)]);
    $u = "{$this->b}/orders/{$o['id']}/refunds";
    $line = $bill['lines'][0]['id'];
    $r1 = ($this->req)('manager', 'POST', $u, ['method' => 'cash', 'reason' => 'One back', 'lines' => [['bill_line_id' => $line, 'quantity' => 1, 'restock' => true]]])->assertCreated()->json('data.refund.id');
    $r2 = ($this->req)('manager', 'POST', $u, ['method' => 'cash', 'reason' => 'Two back', 'lines' => [['bill_line_id' => $line, 'quantity' => 2, 'restock' => true]]])->assertCreated()->json('data.refund.id');

    $rev = ($this->in)(fn () => StockMovement::query()->where('movement_type', 'sale_reversal')->pluck('reference_id')->sort()->values()->all());
    expect($rev)->toBe(collect([$r1, $r2])->sort()->values()->all())
        ->and(($this->onHand)($this->cola))->toBe('24.000')->and(($this->ledgerSum)($this->cola))->toBe('24.000');
});

it('never restocks more than the sale deducted, even when the stock link was raised after the sale', function () {
    [$o, $bill] = ($this->paid)([($this->teaLine)(2)]);
    expect(($this->onHand)($this->cola))->toBe('22.000');
    ($this->link)($this->ids['teaItem'], [$this->cola => '5']);

    ($this->req)('manager', 'POST', "{$this->b}/orders/{$o['id']}/refunds", ['method' => 'cash', 'reason' => 'All back',
        'lines' => [['bill_line_id' => $bill['lines'][0]['id'], 'quantity' => 2, 'restock' => true]]])->assertCreated();
    expect(($this->onHand)($this->cola))->toBe('24.000')->and(($this->ledgerSum)($this->cola))->toBe('24.000');
});

it('commits the payment and audits deduct_failed when deduction throws, then a restock refund adds nothing back', function () {
    app()->instance(InventoryService::class, new class extends InventoryService
    {
        public function deductForOrder($order, string $userId): bool
        {
            parent::deductForOrder($order, $userId);

            throw new RuntimeException('stock down');
        }
    });
    [$o, $bill] = ($this->paid)([($this->teaLine)(2)]);
    app()->forgetInstance(InventoryService::class);

    expect(($this->in)(fn () => DB::connection('tenant')->table('orders')->where('id', $o['id'])->value('status')))->toBe('paid')
        ->and(($this->in)(fn () => DB::connection('tenant')->table('audit_logs')->where('action', 'inventory.deduct_failed')->count()))->toBe(1)
        ->and(($this->onHand)($this->cola))->toBe('24.000');

    // Nothing was deducted, so a "Return to stock" refund is accepted but writes no reversal (agreed behaviour).
    ($this->req)('manager', 'POST', "{$this->b}/orders/{$o['id']}/refunds", ['method' => 'cash', 'reason' => 'Back',
        'lines' => [['bill_line_id' => $bill['lines'][0]['id'], 'quantity' => 1, 'restock' => true]]])->assertCreated();
    expect(($this->onHand)($this->cola))->toBe('24.000')
        ->and(($this->in)(fn () => StockMovement::query()->where('movement_type', 'sale_reversal')->count()))->toBe(0);
});
