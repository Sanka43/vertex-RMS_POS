<?php

use App\Modules\Pos\Order;
use App\Modules\Users\User;
use Illuminate\Support\Str;

require_once __DIR__.'/../M4/Setup.php';

/** M10c c1 offline sync rules (docs/m10c-spec.md §c1): pickup/delivery order.created events follow the online validation. */
beforeEach(function () {
    m4Setup($this);
    $this->device = ($this->req)('cashier', 'POST', '/sync/devices', ['branch_id' => $this->main->id, 'name' => 'Till 1'])->assertCreated()->json('data.device_id');
    $uid = ($this->in)(fn () => User::query()->where('email', "cashier@{$this->tenant->slug}.test")->value('id'));
    $this->create = function (array $p) use ($uid) {
        $c = (string) Str::uuid();
        $ev = ['event_uuid' => (string) Str::uuid(), 'event_type' => 'order.created', 'occurred_at' => now()->toIso8601String(), 'user_id' => $uid,
            'payload' => ['client_order_id' => $c, 'branch_id' => $this->main->id] + $p];

        return [$c, ($this->req)('cashier', 'POST', '/sync/push', ['device_id' => $this->device, 'events' => [$ev]])->assertOk()->json('data.results.0')];
    };
    $this->contact = ['customer_name' => 'Nimal', 'customer_phone' => '0771234567'];
});

it('rejects offline pickup/delivery orders that break the online rules', function () {
    $bad = [
        'pickup without contact' => ['order_type' => 'pickup'],
        'delivery without address' => ['order_type' => 'delivery'] + $this->contact,
        'pickup with a table' => ['order_type' => 'pickup', 'table_id' => $this->ids['T1']] + $this->contact,
        'delivery with a table' => ['order_type' => 'delivery', 'delivery_address' => '12 Galle Rd', 'table_id' => $this->ids['T1']] + $this->contact,
        'fee on pickup' => ['order_type' => 'pickup', 'delivery_fee' => '100.00'] + $this->contact,
        'pickup_at on takeaway' => ['order_type' => 'takeaway', 'pickup_at' => now()->addHour()->toIso8601String()],
        'negative fee' => ['order_type' => 'delivery', 'delivery_address' => '12 Galle Rd', 'delivery_fee' => '-1'] + $this->contact,
        'unknown type' => ['order_type' => 'drive_thru'],
    ];
    foreach ($bad as $why => $p) {
        [$c, $res] = ($this->create)($p);
        expect($res['status'])->toBe('rejected', $why)
            ->and(($this->in)(fn () => Order::query()->where('client_order_id', $c)->exists()))->toBeFalse($why);
    }
});

it('accepts valid offline pickup and delivery orders and keeps their fields', function () {
    [$p, $res] = ($this->create)(['order_type' => 'pickup', 'pickup_at' => '2026-12-23T18:30:00+05:30'] + $this->contact);
    expect($res['status'])->toBe('accepted');
    [$d, $res] = ($this->create)(['order_type' => 'delivery', 'delivery_address' => '12 Galle Road, Colombo 3', 'delivery_fee' => '250.00'] + $this->contact);
    expect($res['status'])->toBe('accepted');

    [$po, $do] = ($this->in)(fn () => [Order::query()->where('client_order_id', $p)->firstOrFail(), Order::query()->where('client_order_id', $d)->firstOrFail()]);
    expect($po->order_type)->toBe('pickup')->and($po->table_id)->toBeNull()->and($po->pickup_at)->not->toBeNull()
        ->and($do->order_type)->toBe('delivery')->and($do->delivery_address)->toBe('12 Galle Road, Colombo 3')
        ->and((string) $do->delivery_fee)->toBe('250.00');
});
