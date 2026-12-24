<?php

use App\Modules\Kitchen\KitchenEvent;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;

require_once __DIR__.'/../M5/Setup.php';

/** M10d §d2: order.ready on the front-of-house channel, its auth, and the ?kitchen_status=ready filter. */
beforeEach(function () {
    m5Setup($this);
    $this->bump = fn (string $itemId, string $from) => ($this->req)('kitchen', 'POST', "{$this->b}/kitchen/ticket-items/$itemId/bump", ['from_status' => $from])->assertOk();
    $this->toReady = function (array $order) {
        $items = collect(($this->tickets)()->json('data'))->firstWhere('order_id', $order['id'])['items'];
        foreach ($items as $it) {
            ($this->bump)($it['id'], 'pending');
            ($this->bump)($it['id'], 'preparing');
        }

        return $items;
    };
    $this->readyEvents = fn () => collect(Event::dispatched(KitchenEvent::class))->map(fn ($e) => $e[0])->filter(fn ($e) => $e->name === 'order.ready')->values();
});

it('broadcasts order.ready once on the transition to ready, with exactly the spec payload', function () {
    Event::fake([KitchenEvent::class]);
    $o = ($this->open)([($this->kottuLine)(), ($this->line)('cheeseKottu')], 'dine_in');
    ($this->send)($o)->assertCreated();
    $items = ($this->toReady)($o);

    $ready = ($this->readyEvents)();
    expect($ready)->toHaveCount(1);
    $e = $ready[0];
    expect($e->broadcastOn()[0]->name)->toBe('private-'.KitchenEvent::channelName($this->tenant->id, $this->main->id, 'foh'))
        ->and(array_keys($e->broadcastWith()))->toBe(['order_id', 'order_number', 'ticket_id', 'station_name', 'order_type', 'table_label', 'assigned_user_id', 'ready_at'])
        ->and($e->payload['order_id'])->toBe($o['id'])->and($e->payload['order_number'])->toBe($o['order_number'])
        ->and($e->payload['ticket_id'])->toBe(collect(($this->tickets)('?status=ready')->json('data'))->firstWhere('order_id', $o['id'])['id'])->and($e->payload['order_type'])->toBe('dine_in')
        ->and($e->payload['table_label'])->toBe('T1')->and($e->payload['station_name'])->toBeString();
    $json = json_encode($e->payload);
    expect(str_contains($json, 'price'))->toBeFalse()->and(str_contains($json, 'total'))->toBeFalse();

    // Serving one item (ready -> served on a still-ready ticket) is no new transition.
    ($this->bump)($items[0]['id'], 'ready');
    expect(($this->readyEvents)())->toHaveCount(1);
});

it('does not fire while the ticket is not yet ready', function () {
    Event::fake([KitchenEvent::class]);
    $o = ($this->open)([($this->kottuLine)(), ($this->line)('cheeseKottu')]);
    ($this->send)($o)->assertCreated();
    $items = collect(($this->tickets)()->json('data.0.items'));
    ($this->bump)($items[0]['id'], 'pending');
    ($this->bump)($items[0]['id'], 'preparing');
    expect(($this->readyEvents)())->toBeEmpty();
});

it('authorises the foh channel for orders.view in that branch only', function () {
    config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'test-key',
        'broadcasting.connections.reverb.secret' => 'test-secret', 'broadcasting.connections.reverb.app_id' => 'test']);
    Broadcast::forgetDrivers();
    require base_path('routes/channels.php');
    $channel = fn ($b, ?string $t = null) => 'private-'.KitchenEvent::channelName($t ?? $this->tenant->id, $b->id, 'foh');
    $auth = function (string $who, string $name) {
        ($this->as)($who);
        app('auth')->forgetGuards();

        return $this->postJson('/api/v1/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => $name],
            ['Authorization' => 'Bearer '.$this->tokens[$who], 'X-Tenant' => $this->tenant->slug]);
    };
    $auth('cashier', $channel($this->main))->assertOk();
    $auth('kandy.manager', $channel($this->kandy))->assertOk();
    $auth('kandy.manager', $channel($this->main))->assertForbidden();
    $auth('owner', $channel($this->main, '00000000-0000-0000-0000-000000000000'))->assertForbidden();

    ($this->in)(fn () => DB::connection('tenant')->table('role_permissions')
        ->where('role_id', DB::connection('tenant')->table('roles')->where('name', 'Kitchen')->value('id'))
        ->where('permission_id', DB::connection('tenant')->table('permissions')->where('permission_code', 'orders.view')->value('id'))->delete());
    Cache::flush();
    $auth('kitchen', $channel($this->main))->assertForbidden();
});

it('lists only orders with a ready, not yet served ticket for ?kitchen_status=ready', function () {
    $ready = ($this->open)([($this->kottuLine)()]);
    ($this->send)($ready)->assertCreated();
    $cooking = ($this->open)([($this->line)('cheeseKottu')]);
    ($this->send)($cooking)->assertCreated();
    $served = ($this->open)([($this->line)('cheeseKottu')]);
    ($this->send)($served)->assertCreated();
    ($this->open)([($this->kottuLine)()]); // never sent

    ($this->toReady)($ready);
    $c = collect(($this->tickets)()->json('data'))->firstWhere('order_id', $cooking['id'])['items'][0];
    ($this->bump)($c['id'], 'pending');
    foreach (($this->toReady)($served) as $it) {
        ($this->bump)($it['id'], 'ready');
    }

    $ids = collect(($this->req)('cashier', 'GET', "{$this->b}/orders?kitchen_status=ready")->assertOk()->json('data'))->pluck('id')->all();
    expect($ids)->toBe([$ready['id']]);
    ($this->req)('cashier', 'GET', "{$this->b}/orders?kitchen_status=served")->assertUnprocessable();
});

it('keeps the bump successful when the broadcaster fails', function () {
    $o = ($this->open)([($this->kottuLine)()]);
    ($this->send)($o)->assertCreated();
    Event::listen(KitchenEvent::class, function (KitchenEvent $e) {
        if ($e->name === 'order.ready') {
            throw new RuntimeException('Reverb down');
        }
    });
    Log::spy();
    ($this->toReady)($o);
    Log::shouldHaveReceived('warning')->withArgs(fn ($m, $ctx) => $ctx['event'] === 'order.ready')->once();
    expect(collect(($this->tickets)('?status=ready')->json('data'))->pluck('order_id')->all())->toContain($o['id']);
});

it('lists a ready order opened on the previous business date unless a date is given', function () {
    $o = ($this->open)([($this->kottuLine)()]);
    ($this->send)($o)->assertCreated();
    ($this->toReady)($o);
    $yesterday = ($this->in)(function () use ($o) {
        $d = date('Y-m-d', strtotime(substr(DB::connection('tenant')->table('orders')->where('id', $o['id'])->value('business_date'), 0, 10).' -1 day'));
        DB::connection('tenant')->table('orders')->where('id', $o['id'])->update(['business_date' => $d]);

        return $d;
    });

    $list = fn (string $q) => collect(($this->req)('cashier', 'GET', "{$this->b}/orders?$q")->assertOk()->json('data'))->pluck('id')->all();
    expect($list('kitchen_status=ready'))->toBe([$o['id']]);
    app('auth')->forgetGuards();
    expect($list('kitchen_status=ready&business_date='.date('Y-m-d', strtotime($yesterday.' +1 day'))))->toBe([]);
    app('auth')->forgetGuards();
    expect($list('kitchen_status=ready&business_date='.$yesterday))->toBe([$o['id']]);
    app('auth')->forgetGuards();
    expect($list('status=open'))->not->toContain($o['id']);
});
