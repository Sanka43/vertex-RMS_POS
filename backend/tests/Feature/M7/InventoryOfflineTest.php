<?php

use App\Modules\Inventory\StockMovement;
use App\Modules\Menu\ItemVariant;
use App\Modules\Users\User;
use Illuminate\Support\Str;

require_once __DIR__.'/Setup.php';

/** M7 offline: deduction happens at the synced payment, once, and waits for a manager on total_mismatch. */
beforeEach(function () {
    m7Setup($this);
    ($this->unlinkTaxes)($this->ids['teaItem']);
    $this->teaPrice = ($this->in)(fn () => ItemVariant::query()->whereKey($this->ids['tea'])->value('base_price'));
    $this->cola = ($this->stockItem)('COLA');
    ($this->opening)($this->cola, '24');
    ($this->link)($this->ids['teaItem'], [$this->cola => '1']);
    $this->device = ($this->req)('cashier', 'POST', '/sync/devices', ['branch_id' => $this->main->id, 'name' => 'Till'])->assertCreated()->json('data.device_id');
    $uid = ($this->in)(fn () => User::query()->where('email', "cashier@{$this->tenant->slug}.test")->value('id'));
    $ev = fn (string $type, array $p) => ['event_uuid' => (string) Str::uuid(), 'event_type' => $type, 'occurred_at' => now()->toIso8601String(), 'payload' => $p, 'user_id' => $uid];
    $this->sale = function (int $qty, ?string $paid = null) use ($ev) {
        $c = (string) Str::uuid();
        $paid ??= number_format((float) $this->teaPrice * $qty, 2, '.', '');

        return [
            $ev('order.created', ['client_order_id' => $c, 'branch_id' => $this->main->id, 'order_type' => 'takeaway']),
            $ev('order.item_added', ['client_order_id' => $c, 'client_line_id' => (string) Str::uuid(), 'menu_item_id' => $this->ids['teaItem'],
                'variant_id' => $this->ids['tea'], 'quantity' => $qty, 'unit_price' => $this->teaPrice]),
            $ev('payment.cash', ['client_order_id' => $c, 'amount' => $paid, 'tendered' => '5000.00', 'grand_total' => $paid]),
        ];
    };
    $this->push = fn (array $events) => ($this->req)('cashier', 'POST', '/sync/push', ['device_id' => $this->device, 'events' => $events])->assertOk()->json('data.results');
});

it('deducts a synced cash sale once, even when the push is repeated', function () {
    $events = ($this->sale)(2);
    expect(array_column(($this->push)($events), 'status'))->toBe(['accepted', 'accepted', 'accepted']);
    expect(($this->onHand)($this->cola))->toBe('22.000');
    ($this->push)($events);
    expect(($this->onHand)($this->cola))->toBe('22.000')
        ->and(($this->in)(fn () => StockMovement::query()->where('movement_type', 'sale')->count()))->toBe(1);
});

it('deducts nothing while cash is held behind total_mismatch, then deducts on manager accept', function () {
    $res = ($this->push)(($this->sale)(2, '1.00'));
    expect($res[2]['conflict']['conflict_type'])->toBe('total_mismatch')->and(($this->onHand)($this->cola))->toBe('24.000');
    ($this->req)('manager', 'POST', "/sync/conflicts/{$res[2]['conflict']['id']}/resolve", ['action' => 'accept'])->assertOk();
    expect(($this->onHand)($this->cola))->toBe('22.000');
});

it('deducts nothing when a manager voids the held cash', function () {
    $res = ($this->push)(($this->sale)(3, '1.00'));
    ($this->req)('manager', 'POST', "/sync/conflicts/{$res[2]['conflict']['id']}/resolve", ['action' => 'void'])->assertOk();
    expect(($this->onHand)($this->cola))->toBe('24.000');
});
