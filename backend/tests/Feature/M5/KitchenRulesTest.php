<?php

use App\Modules\Business\Branch;
use App\Modules\Kitchen\KitchenEvent;
use App\Modules\Kitchen\KitchenService;
use App\Modules\Pos\Order;
use App\Modules\Users\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

require_once __DIR__.'/Setup.php';

beforeEach(fn () => m5Setup($this));

it('enforces permissions and branch scope on the API (spec 6.6)', function () {
    $o = ($this->open)([($this->kottuLine)()]);
    ($this->send)($o, 'kitchen')->assertForbidden();
    ($this->req)('kitchen', 'POST', "{$this->b}/kitchen/stations", ['name' => 'Grill', 'station_code' => 'GRILL'])->assertForbidden();
    ($this->send)($o, 'cashier')->assertCreated();
    $ticket = ($this->tickets)()->json('data.0');
    $item = $ticket['items'][0];
    ($this->req)('cashier', 'GET', "{$this->b}/kitchen/tickets")->assertOk();
    ($this->req)('cashier', 'POST', "{$this->b}/kitchen/ticket-items/{$item['id']}/bump", ['from_status' => 'pending'])->assertForbidden();
    ($this->req)('cashier', 'PATCH', "{$this->b}/kitchen/tickets/{$ticket['id']}/priority", ['priority' => 'rush'])->assertForbidden();
    ($this->req)('kitchen', 'POST', "{$this->b}/kitchen/ticket-items/{$item['id']}/bump", ['from_status' => 'pending'])->assertOk();

    // KANDY manager: 403 on MAIN, 404 for MAIN ids through KANDY.
    $k = "/branches/{$this->kandy->id}/kitchen";
    ($this->req)('kandy.manager', 'GET', "{$this->b}/kitchen/tickets")->assertForbidden();
    ($this->req)('kandy.manager', 'POST', "{$this->b}/kitchen/tickets/{$ticket['id']}/bump")->assertForbidden();
    ($this->req)('kandy.manager', 'GET', "$k/tickets/{$ticket['id']}")->assertNotFound();
    ($this->req)('kandy.manager', 'POST', "$k/ticket-items/{$item['id']}/bump", ['from_status' => 'preparing'])->assertNotFound();
    ($this->req)('kandy.manager', 'PATCH', "$k/stations/{$ticket['station_id']}", ['name' => 'X'])->assertNotFound();
    ($this->req)('kandy.manager', 'POST', "/branches/{$this->kandy->id}/orders/{$o['id']}/send", ['version' => 1])->assertNotFound();
    $kStation = ($this->req)('kandy.manager', 'GET', "$k/stations")->assertOk()->json('data.0.id');
    ($this->req)('kandy.manager', 'PUT', "$k/stations/$kStation/items", ['menu_item_ids' => [$this->ids['kottuItem']]])->assertOk();
    expect(($this->req)('kitchen', 'GET', "{$this->b}/kitchen/routes")->json('data.routes'))->toBe([]);
});

it('authorizes the branch kitchen channel like the API (spec 6.6, D11)', function () {
    config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'test-key',
        'broadcasting.connections.reverb.secret' => 'test-secret', 'broadcasting.connections.reverb.app_id' => 'test']);
    Broadcast::forgetDrivers();
    require base_path('routes/channels.php');

    $channel = fn (Branch $b, ?string $tenantId = null) => 'private-'.KitchenEvent::channelName($tenantId ?? $this->tenant->id, $b->id);
    $auth = function (string $who, string $channelName, bool $withTenant = true) {
        ($this->as)($who);
        app('auth')->forgetGuards();

        return $this->postJson('/api/v1/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => $channelName],
            ['Authorization' => 'Bearer '.$this->tokens[$who]] + ($withTenant ? ['X-Tenant' => $this->tenant->slug] : []));
    };

    expect($auth('kitchen', $channel($this->main))->assertOk()->json('auth'))->toStartWith('test-key:');
    $auth('cashier', $channel($this->main))->assertOk();
    $auth('kandy.manager', $channel($this->kandy))->assertOk();
    $auth('kandy.manager', $channel($this->main))->assertForbidden();
    $auth('owner', $channel($this->main, '00000000-0000-0000-0000-000000000000'))->assertForbidden();
    $auth('owner', $channel($this->main), withTenant: false)->assertStatus(404);
    $this->postJson('/api/v1/broadcasting/auth', ['socket_id' => '1.2', 'channel_name' => $channel($this->main)], ['X-Tenant' => $this->tenant->slug])->assertUnauthorized();
});

it('broadcasts after commit only, without prices (spec 6.7)', function () {
    Event::fake([KitchenEvent::class]);
    $o = ($this->open)([($this->kottuLine)(), ($this->line)('cheeseKottu')]);
    ($this->send)($o)->assertCreated();
    Event::assertDispatchedTimes(KitchenEvent::class, 1);
    Event::assertDispatched(KitchenEvent::class, function (KitchenEvent $e) {
        $json = json_encode($e->broadcastWith());

        return $e->broadcastAs() === 'kitchen.ticket.created' && $e->broadcastOn()[0]->name === 'private-'.KitchenEvent::channelName($this->tenant->id, $this->main->id)
            && count($e->payload['items']) === 2 && ! str_contains($json, 'price') && ! str_contains($json, 'total') && ! str_contains($json, '1250');
    });

    $item = ($this->tickets)()->json('data.0.items.0');
    ($this->req)('kitchen', 'POST', "{$this->b}/kitchen/ticket-items/{$item['id']}/bump", ['from_status' => 'pending'])->assertOk();
    Event::assertDispatched(KitchenEvent::class, fn ($e) => $e->name === 'kitchen.item.updated' && $e->payload['status'] === 'preparing'
        && $e->payload['line_kitchen_status'] === 'preparing' && $e->payload['order_line_id'] === $item['order_line_id']);
    Event::assertDispatched(KitchenEvent::class, fn ($e) => $e->name === 'kitchen.ticket.updated' && $e->payload['status'] === 'in_progress');
    ($this->station)('Grill', 'GRILL');
    Event::assertDispatched(KitchenEvent::class, fn ($e) => $e->name === 'kitchen.station.updated');

    // A send that rolls back broadcasts nothing.
    $o2 = ($this->open)([($this->line)('limeJuice')]);
    $before = count(Event::dispatched(KitchenEvent::class));
    ($this->in)(function () use ($o2) {
        $user = User::query()->where('email', "cashier@{$this->tenant->slug}.test")->firstOrFail();
        try {
            DB::connection('tenant')->transaction(function () use ($o2, $user) {
                app(KitchenService::class)->send(Branch::query()->findOrFail($this->main->id), Order::query()->findOrFail($o2['id']), $user);
                throw new RuntimeException('rollback');
            });
        } catch (RuntimeException) {
        }
    });
    expect(count(Event::dispatched(KitchenEvent::class)))->toBe($before)
        ->and(($this->order)($o2['id'])['lines'][0]['kitchen_status'])->toBe('pending');
});

it('polls with updated_since and returns meta.server_time (spec 6.8)', function () {
    $o = ($this->open)([($this->kottuLine)()]);
    ($this->send)($o)->assertCreated();
    $this->travel(1)->seconds();
    $first = ($this->tickets)();
    $since = $first->json('meta.server_time');
    expect($since)->not->toBeNull()->and($first->json('meta'))->toHaveKeys(['total', 'page', 'per_page']);
    expect(($this->tickets)('?updated_since='.urlencode($since))->json('data'))->toBe([]);

    $this->travel(2)->seconds();
    $ticket = $first->json('data.0');
    foreach (range(1, 3) as $_) {
        ($this->req)('kitchen', 'POST', "{$this->b}/kitchen/tickets/{$ticket['id']}/bump")->assertOk();
    }
    expect(($this->tickets)()->json('data'))->toBe([]); // completed drops off the default list
    $changed = ($this->tickets)('?updated_since='.urlencode($since))->json('data');
    expect($changed)->toHaveCount(1)->and($changed[0]['status'])->toBe('completed');
    expect(($this->tickets)('?status=completed')->json('data.0.id'))->toBe($ticket['id']);
    ($this->req)('kitchen', 'GET', "{$this->b}/kitchen/tickets?status=done")->assertStatus(422);
});

it('audits station changes and send batches, logs bumps as kitchen events only (spec 6.9)', function () {
    $n = ($this->auditCount)();
    $grill = ($this->station)('Grill', 'GRILL');
    ($this->req)('manager', 'PUT', "{$this->b}/kitchen/stations/{$grill['id']}/items", ['menu_item_ids' => [$this->ids['kottuItem']]])->assertOk();
    $actions = ($this->in)(fn () => DB::connection('tenant')->table('audit_logs')->orderBy('created_at')->orderBy('id')->skip($n)->take(10)->pluck('action')->all());
    expect($actions)->toBe(['created', 'routing_changed']);

    $o = ($this->open)([($this->kottuLine)(), ($this->line)('cheeseKottu')]);
    $n = ($this->auditCount)();
    $sent = ($this->send)($o)->assertCreated()->json('data');
    expect(($this->auditCount)())->toBe($n + 1);
    $row = ($this->in)(fn () => DB::connection('tenant')->table('audit_logs')->where('action', 'sent_to_kitchen')->first());
    expect(json_decode($row->new_values, true)['ticket_ids'])->toEqualCanonicalizing(collect($sent['tickets'])->pluck('id')->all());

    $n = ($this->auditCount)();
    $t = $sent['tickets'][0]['id'];
    ($this->req)('kitchen', 'POST', "{$this->b}/kitchen/tickets/$t/bump")->assertOk();
    ($this->req)('kitchen', 'PATCH', "{$this->b}/kitchen/tickets/$t/priority", ['priority' => 'rush'])->assertOk();
    ($this->req)('kitchen', 'POST', "{$this->b}/kitchen/tickets/$t/recall")->assertOk();
    expect(($this->auditCount)())->toBe($n);
    $events = ($this->in)(fn () => DB::connection('tenant')->table('kitchen_ticket_events')->where('ticket_id', $t)->orderBy('created_at')->orderBy('id')->pluck('event_type')->all());
    expect($events)->toBe(['sent', 'bumped', 'rush_on', 'recalled']);

    foreach (['UPDATE kitchen_ticket_events SET event_type = event_type', 'DELETE FROM kitchen_ticket_events', 'DELETE FROM kitchen_tickets'] as $sql) {
        expect(fn () => ($this->in)(fn () => DB::connection('tenant')->statement($sql)))->toThrow(QueryException::class);
    }
});
