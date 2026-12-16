<?php

use App\Core\Tenant\TenantManager;
use App\Modules\Business\Branch;
use App\Modules\Kitchen\KitchenEvent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

require_once __DIR__.'/Setup.php';

/*
 * M5 step 6 (Vera): gaps against docs/m5-spec.md section 6 and section 9, on top of the
 * Flow, Rules and Security tests.
 */
beforeEach(fn () => m5Setup($this));
afterEach(fn () => Carbon::setTestNow());

/** Every kitchen row of MAIN plus counts, to prove refused writes change nothing. */
function kdsSnapshot(object $t): array
{
    return ($t->in)(fn () => [
        'stations' => DB::connection('tenant')->table('kitchen_stations')->orderBy('id')->get(['id', 'name', 'station_code', 'is_default', 'archived_at'])->toArray(),
        'routes' => DB::connection('tenant')->table('kitchen_station_menu_items')->count(),
        'tickets' => DB::connection('tenant')->table('kitchen_tickets')->orderBy('id')->get(['id', 'status', 'priority'])->toArray(),
        'items' => DB::connection('tenant')->table('kitchen_ticket_items')->orderBy('id')->get(['id', 'status'])->toArray(),
        'events' => DB::connection('tenant')->table('kitchen_ticket_events')->count(),
        'audit' => DB::connection('tenant')->table('audit_logs')->count(),
        'lines' => DB::connection('tenant')->table('order_lines')->orderBy('id')->pluck('kitchen_status')->all(),
    ]);
}

/** Recursively collect array keys, to check broadcast payloads for price-like fields. */
function payloadKeys(array $a): array
{
    $keys = [];
    foreach ($a as $k => $v) {
        $keys[] = (string) $k;
        if (is_array($v)) {
            $keys = [...$keys, ...payloadKeys($v)];
        }
    }

    return $keys;
}

it('moves exactly one step per bump, for items and tickets, and a repeated tap cannot skip', function () {
    $o = ($this->open)([($this->kottuLine)(), ($this->line)('cheeseKottu')]);
    ($this->send)($o)->assertCreated();
    $ticket = ($this->tickets)()->json('data.0');
    [$a, $b] = $ticket['items'];
    $u = "{$this->b}/kitchen";
    $events = fn () => ($this->in)(fn () => DB::connection('tenant')->table('kitchen_ticket_events')->where('ticket_id', $ticket['id'])->where('event_type', 'bumped')->count());

    // Item bump: pending -> preparing only. The same tap again (same from_status) is a 409, not a second step.
    $t = ($this->req)('kitchen', 'POST', "$u/ticket-items/{$a['id']}/bump", ['from_status' => 'pending'])->assertOk()->json('data');
    expect(collect($t['items'])->firstWhere('id', $a['id'])['status'])->toBe('preparing');
    ($this->req)('kitchen', 'POST', "$u/ticket-items/{$a['id']}/bump", ['from_status' => 'pending'])
        ->assertStatus(409)->assertJsonPath('error.code', 'kitchen_status_conflict');
    // from_status is required: the API never guesses the current state.
    ($this->req)('kitchen', 'POST', "$u/ticket-items/{$a['id']}/bump", [])->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    $item = ($this->req)('kitchen', 'GET', "$u/tickets/{$ticket['id']}")->json('data.items');
    expect(collect($item)->firstWhere('id', $a['id'])['status'])->toBe('preparing')
        ->and(collect($item)->firstWhere('id', $a['id'])['ready_at'])->toBeNull()
        ->and($events())->toBe(1);

    // preparing -> ready, one step; ready_at set, served_at not.
    $t = ($this->req)('kitchen', 'POST', "$u/ticket-items/{$a['id']}/bump", ['from_status' => 'preparing'])->assertOk()->json('data');
    $ia = collect($t['items'])->firstWhere('id', $a['id']);
    expect($ia['status'])->toBe('ready')->and($ia['ready_at'])->not->toBeNull()->and($ia['served_at'])->toBeNull();

    // Ticket bump: each call moves one item group one step. b goes pending -> preparing, never further.
    $statuses = fn () => collect(($this->req)('kitchen', 'GET', "$u/tickets/{$ticket['id']}")->json('data.items'))->pluck('status', 'id');
    $before = $events();
    ($this->req)('kitchen', 'POST', "$u/tickets/{$ticket['id']}/bump")->assertOk();
    $s = $statuses();
    expect(array_count_values($s->all()))->toBe(array_count_values(['ready', 'preparing']))->and($events())->toBe($before + 1);

    // Every bump changes exactly one status by exactly one step, until completed.
    $order = ['pending' => 0, 'preparing' => 1, 'ready' => 2, 'served' => 3];
    $prev = $s;
    $guard = 0;
    while (($this->req)('kitchen', 'GET', "$u/tickets/{$ticket['id']}")->json('data.status') !== 'completed' && $guard++ < 10) {
        ($this->req)('kitchen', 'POST', "$u/tickets/{$ticket['id']}/bump")->assertOk();
        $now = $statuses();
        $moves = $now->map(fn ($st, $id) => $order[$st] - $order[$prev[$id]])->filter()->values()->all();
        expect($moves)->not->toBeEmpty()->and(array_unique($moves))->toBe([1]);
        $prev = $now;
    }
    expect($prev->unique()->values()->all())->toBe(['served'])
        ->and(collect(($this->order)($o['id'])['lines'])->pluck('kitchen_status')->unique()->values()->all())->toBe(['served']);
});

it('allows recall inside the 30-minute window and refuses it after (Carbon::setTestNow)', function () {
    $day = testDay(); // read before freezing time
    Carbon::setTestNow(Carbon::parse($day.' 06:00:00', 'UTC'));
    $o = ($this->open)([($this->kottuLine)()]);
    ($this->send)($o)->assertCreated();
    $ticket = ($this->tickets)()->json('data.0');
    $item = $ticket['items'][0];
    $u = "{$this->b}/kitchen";
    ($this->req)('kitchen', 'POST', "$u/ticket-items/{$item['id']}/bump", ['from_status' => 'pending'])->assertOk();

    Carbon::setTestNow(Carbon::parse($day.' 06:29:59', 'UTC'));
    ($this->req)('kitchen', 'POST', "$u/ticket-items/{$item['id']}/recall", ['from_status' => 'preparing'])->assertOk()->assertJsonPath('data.items.0.status', 'pending');
    ($this->req)('kitchen', 'POST', "$u/ticket-items/{$item['id']}/bump", ['from_status' => 'pending'])->assertOk();

    // Window counts from the last change (06:29:59), so 06:59:58 is fine for the item, 07:00:01 is not.
    Carbon::setTestNow(Carbon::parse($day.' 07:00:01', 'UTC'));
    $snap = kdsSnapshot($this);
    ($this->req)('kitchen', 'POST', "$u/ticket-items/{$item['id']}/recall", ['from_status' => 'preparing'])
        ->assertStatus(422)->assertJsonPath('error.code', 'recall_window_expired');
    ($this->req)('kitchen', 'POST', "$u/tickets/{$ticket['id']}/recall")
        ->assertStatus(422)->assertJsonPath('error.code', 'recall_window_expired');
    expect(kdsSnapshot($this))->toEqual($snap);

    // Recall before pending is an invalid transition, not a window problem.
    $o2 = ($this->open)([($this->kottuLine)()]);
    ($this->send)($o2)->assertCreated();
    $p = collect(($this->tickets)()->json('data'))->firstWhere('order_id', $o2['id'])['items'][0];
    ($this->req)('kitchen', 'POST', "$u/ticket-items/{$p['id']}/recall", ['from_status' => 'pending'])
        ->assertStatus(422)->assertJsonPath('error.code', 'invalid_kitchen_transition');
});

it('restarts ticket numbers at the branch-timezone midnight, not UTC', function () {
    ($this->in)(fn () => Branch::query()->whereKey($this->main->id)->update(['timezone' => 'Asia/Colombo']));
    $sendNew = function () {
        $o = ($this->open)([($this->kottuLine)()]);

        return ($this->send)($o)->assertCreated()->json('data');
    };

    [$day, $next] = [testDay(), testDay(2)]; // read before freezing time
    Carbon::setTestNow(Carbon::parse($day.' 18:20:00', 'UTC')); // 23:50 in Colombo
    expect([$sendNew()['ticket_number'], $sendNew()['ticket_number']])->toBe([1, 2]);

    Carbon::setTestNow(Carbon::parse($day.' 18:31:00', 'UTC')); // 00:01 next day in Colombo, still $day in UTC
    $c = $sendNew();
    expect($c['ticket_number'])->toBe(1);
    $date = ($this->in)(fn () => DB::connection('tenant')->table('kitchen_tickets')->where('send_batch_id', $c['send_batch_id'])->value('business_date'));
    expect(substr((string) $date, 0, 10))->toBe($next);
    expect($sendNew()['ticket_number'])->toBe(2);
});

it('cancels the kitchen item when a sent, preparing or ready line is voided, and leaves a served one', function () {
    Event::fake([KitchenEvent::class]);
    $o = ($this->open)([($this->kottuLine)(), ($this->line)('cheeseKottu'), ($this->kottuLine)(1), ($this->line)('cheeseKottu', 2)]);
    ($this->send)($o)->assertCreated();
    $items = collect(($this->tickets)()->json('data.0.items'));
    $u = "{$this->b}/kitchen/ticket-items";
    // items[0] sent(pending), items[1] preparing, items[2] ready, items[3] served
    foreach ([[1, ['pending']], [2, ['pending', 'preparing']], [3, ['pending', 'preparing', 'ready']]] as [$i, $steps]) {
        foreach ($steps as $from) {
            ($this->req)('kitchen', 'POST', "$u/{$items[$i]['id']}/bump", ['from_status' => $from])->assertOk();
        }
    }
    $o = ($this->order)($o['id']);
    foreach ($items as $it) {
        $o = ($this->req)('cashier', 'POST', "{$this->b}/orders/{$o['id']}/lines/{$it['order_line_id']}/void", ['version' => $o['version'], 'reason' => 'Changed mind'])->assertOk()->json('data');
    }
    $t = ($this->tickets)('?status=new,in_progress,ready,completed,cancelled')->json('data.0');
    expect(collect($t['items'])->pluck('status')->all())->toBe(['cancelled', 'cancelled', 'cancelled', 'served']);
    $lines = collect($o['lines'])->keyBy('id');
    expect($items->map(fn ($it) => $lines[$it['order_line_id']]['kitchen_status'])->all())->toBe(['cancelled', 'cancelled', 'cancelled', 'served']);
    expect($items->filter(fn ($it) => $lines[$it['order_line_id']]['voided_at'] === null))->toBeEmpty();

    // Each cancel broadcast once; the served item got no cancel.
    $cancels = collect(Event::dispatched(KitchenEvent::class))->map(fn ($e) => $e[0])
        ->filter(fn ($e) => $e->name === 'kitchen.item.updated' && $e->payload['status'] === 'cancelled');
    expect($cancels->pluck('payload.id')->sort()->values()->all())->toBe($items->take(3)->pluck('id')->sort()->values()->all());
    $cancelEvents = ($this->in)(fn () => DB::connection('tenant')->table('kitchen_ticket_events')->where('event_type', 'cancelled')->pluck('ticket_item_id')->all());
    expect($cancelEvents)->toEqualCanonicalizing($items->take(3)->pluck('id')->all());
});

it('sends only pending kitchen lines when a bill is issued, and audits the batch', function () {
    $o = ($this->open)([($this->kottuLine)()]);
    $first = ($this->send)($o)->assertCreated()->json('data');
    $o = ($this->order)($o['id']);
    $o = ($this->req)('cashier', 'POST', "{$this->b}/orders/{$o['id']}/lines", ['version' => $o['version'],
        'lines' => [($this->line)('cheeseKottu'), ($this->teaLine)()]])->assertCreated()->json('data');
    $n = ($this->auditCount)();
    $ticketsBefore = ($this->in)(fn () => DB::connection('tenant')->table('kitchen_tickets')->count());

    ($this->req)('cashier', 'POST', "{$this->b}/orders/{$o['id']}/bill", ['version' => $o['version']])->assertCreated();

    $lines = collect(($this->order)($o['id'])['lines']);
    expect($lines->pluck('kitchen_status')->all())->toBe(['sent', 'sent', 'served']); // tea is not a kitchen item
    $new = ($this->in)(fn () => DB::connection('tenant')->table('kitchen_tickets')->where('order_id', $o['id'])->where('send_batch_id', '!=', $first['send_batch_id'])->get());
    expect($new)->toHaveCount(1)->and(($this->in)(fn () => DB::connection('tenant')->table('kitchen_tickets')->count()))->toBe($ticketsBefore + 1)
        ->and($new[0]->ticket_number)->toBe(2);
    $items = ($this->in)(fn () => DB::connection('tenant')->table('kitchen_ticket_items')->where('ticket_id', $new[0]->id)->pluck('order_line_id')->all());
    expect($items)->toBe([$lines[1]['id']]);
    $actions = ($this->in)(fn () => DB::connection('tenant')->table('audit_logs')->orderBy('created_at')->orderBy('id')->skip($n)->take(10)->pluck('action')->all());
    expect($actions)->toContain('sent_to_kitchen');

    // A bill with nothing pending sends nothing.
    $o2 = ($this->open)([($this->kottuLine)()]);
    ($this->send)($o2)->assertCreated();
    $o2 = ($this->order)($o2['id']);
    $count = ($this->in)(fn () => DB::connection('tenant')->table('kitchen_tickets')->count());
    ($this->req)('cashier', 'POST', "{$this->b}/orders/{$o2['id']}/bill", ['version' => $o2['version']])->assertCreated();
    expect(($this->in)(fn () => DB::connection('tenant')->table('kitchen_tickets')->count()))->toBe($count);
});

it('gives cashier 403 on every KDS write and kitchen 403 on send and station writes, with no change', function () {
    $grill = ($this->station)('Grill', 'GRILL');
    $o = ($this->open)([($this->kottuLine)()]);
    ($this->send)($o)->assertCreated();
    $ticket = ($this->tickets)()->json('data.0');
    $item = $ticket['items'][0];
    $o2 = ($this->open)([($this->kottuLine)()]);
    $k = "{$this->b}/kitchen";

    $stationWrites = [
        ['POST', "$k/stations", ['name' => 'Fry', 'station_code' => 'FRY']],
        ['PATCH', "$k/stations/{$grill['id']}", ['name' => 'Wok']],
        ['POST', "$k/stations/{$grill['id']}/archive", []],
        ['POST', "$k/stations/{$grill['id']}/restore", []],
        ['PUT', "$k/stations/{$grill['id']}/items", ['menu_item_ids' => [$this->ids['kottuItem']]]],
    ];
    $kdsWrites = [
        ['POST', "$k/tickets/{$ticket['id']}/bump", []],
        ['POST', "$k/tickets/{$ticket['id']}/recall", []],
        ['PATCH', "$k/tickets/{$ticket['id']}/priority", ['priority' => 'rush']],
        ['POST', "$k/ticket-items/{$item['id']}/bump", ['from_status' => 'pending']],
        ['POST', "$k/ticket-items/{$item['id']}/recall", ['from_status' => 'pending']],
    ];
    $send = [['POST', "{$this->b}/orders/{$o2['id']}/send", ['version' => $o2['version']]]];

    $snap = kdsSnapshot($this);
    foreach ([...$stationWrites, ...$kdsWrites] as [$m, $uri, $body]) {
        ($this->req)('cashier', $m, $uri, $body)->assertForbidden();
    }
    foreach ([...$stationWrites, ...$send] as [$m, $uri, $body]) {
        ($this->req)('kitchen', $m, $uri, $body)->assertForbidden();
    }
    expect(kdsSnapshot($this))->toEqual($snap);

    // Reads stay open to both (D3 permission table).
    foreach (['cashier', 'kitchen'] as $who) {
        ($this->req)($who, 'GET', "$k/stations")->assertOk();
        ($this->req)($who, 'GET', "$k/routes")->assertOk();
        ($this->req)($who, 'GET', "$k/tickets/{$ticket['id']}")->assertOk();
    }
});

it('gives a Kandy manager 404 on MAIN tickets and stations through Kandy, 403 through MAIN, with no change', function () {
    $grill = ($this->station)('Grill', 'GRILL');
    $o = ($this->open)([($this->kottuLine)()]);
    ($this->send)($o)->assertCreated();
    $ticket = ($this->tickets)()->json('data.0');
    $item = $ticket['items'][0];

    $routes = fn (string $k) => [
        ['GET', "$k/tickets/{$ticket['id']}", []],
        ['POST', "$k/tickets/{$ticket['id']}/bump", []],
        ['POST', "$k/tickets/{$ticket['id']}/recall", []],
        ['PATCH', "$k/tickets/{$ticket['id']}/priority", ['priority' => 'rush']],
        ['POST', "$k/ticket-items/{$item['id']}/bump", ['from_status' => 'pending']],
        ['POST', "$k/ticket-items/{$item['id']}/recall", ['from_status' => 'pending']],
        ['PATCH', "$k/stations/{$grill['id']}", ['name' => 'Wok']],
        ['POST', "$k/stations/{$grill['id']}/archive", []],
        ['POST', "$k/stations/{$grill['id']}/restore", []],
        ['PUT', "$k/stations/{$grill['id']}/items", ['menu_item_ids' => [$this->ids['kottuItem']]]],
    ];
    $snap = kdsSnapshot($this);
    foreach ($routes("/branches/{$this->kandy->id}/kitchen") as [$m, $uri, $body]) {
        ($this->req)('kandy.manager', $m, $uri, $body)->assertNotFound();
    }
    foreach ([...$routes("{$this->b}/kitchen"), ['GET', "{$this->b}/kitchen/tickets", []], ['GET', "{$this->b}/kitchen/stations", []],
        ['GET', "{$this->b}/kitchen/routes", []], ['POST', "{$this->b}/kitchen/stations", ['name' => 'Fry', 'station_code' => 'FRY']]] as [$m, $uri, $body]) {
        ($this->req)('kandy.manager', $m, $uri, $body)->assertForbidden();
    }
    expect(kdsSnapshot($this))->toEqual($snap);

    // Kandy's own list never shows MAIN tickets.
    expect(($this->req)('kandy.manager', 'GET', "/branches/{$this->kandy->id}/kitchen/tickets?status=new,in_progress,ready,completed,cancelled")->json('data'))->toBe([]);
});

it('broadcasts no price or total fields in any kitchen event', function () {
    Event::fake([KitchenEvent::class]);
    $grill = ($this->station)('Grill', 'GRILL');
    ($this->req)('manager', 'PUT', "{$this->b}/kitchen/stations/{$grill['id']}/items", ['menu_item_ids' => [$this->ids['cheeseItem']]])->assertOk();
    $o = ($this->open)([($this->kottuLine)(3), ($this->line)('cheeseKottu', 2), ($this->line)('limeJuice')]);
    ($this->send)($o, 'cashier', ['priority' => 'rush'])->assertCreated();
    $tickets = ($this->tickets)()->json('data');
    $t = $tickets[0];
    ($this->req)('kitchen', 'POST', "{$this->b}/kitchen/tickets/{$t['id']}/bump")->assertOk();
    ($this->req)('kitchen', 'POST', "{$this->b}/kitchen/tickets/{$t['id']}/recall")->assertOk();
    ($this->req)('kitchen', 'PATCH', "{$this->b}/kitchen/tickets/{$t['id']}/priority", ['priority' => 'normal'])->assertOk();
    $o = ($this->order)($o['id']);
    ($this->req)('manager', 'POST', "{$this->b}/orders/{$o['id']}/cancel", ['version' => $o['version'], 'reason' => 'Customer left'])->assertOk();

    $events = collect(Event::dispatched(KitchenEvent::class))->map(fn ($e) => $e[0]);
    expect($events->map(fn ($e) => $e->broadcastAs())->unique()->sort()->values()->all())
        ->toBe(['kitchen.item.updated', 'kitchen.station.updated', 'kitchen.ticket.created', 'kitchen.ticket.updated']);

    $prices = ($this->in)(fn () => DB::connection('tenant')->table('order_lines')->where('order_id', $o['id'])
        ->get()->flatMap(fn ($r) => collect((array) $r)->filter(fn ($v, $k) => preg_match('/price|total|amount|subtotal/', $k))->values())->map(fn ($v) => (string) $v)->unique()->values()->all());
    foreach ($events as $e) {
        $payload = $e->broadcastWith();
        $keys = payloadKeys($payload);
        foreach ($keys as $key) {
            expect($key)->not->toMatch('/price|total|amount|subtotal|tax|discount|cost/i');
        }
        $json = json_encode($payload);
        foreach ($prices as $p) {
            if ((float) $p > 0) {
                expect($json)->not->toContain('"'.$p.'"');
            }
        }
    }
});

it('refuses the kitchen channel for another branch and another tenant', function () {
    config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'test-key',
        'broadcasting.connections.reverb.secret' => 'test-secret', 'broadcasting.connections.reverb.app_id' => 'test']);
    Broadcast::forgetDrivers();
    require base_path('routes/channels.php');

    $other = $this->newTenant('Beta Bistro');
    $otherBranch = app(TenantManager::class)->run($other, fn () => Branch::query()->value('id'));
    $auth = function (string $who, string $channelName, ?string $slug = null) {
        ($this->as)($who);
        app('auth')->forgetGuards();

        return $this->postJson('/api/v1/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => $channelName],
            ['Authorization' => 'Bearer '.$this->tokens[$who], 'X-Tenant' => $slug ?? $this->tenant->slug]);
    };
    $ch = fn (string $tenantId, ?string $branchId) => 'private-'.KitchenEvent::channelName($tenantId, (string) $branchId);

    // Other branch, same tenant: cashier and kitchen are scoped to MAIN.
    foreach (['cashier', 'kitchen'] as $who) {
        $auth($who, $ch($this->tenant->id, $this->main->id))->assertOk();
        $auth($who, $ch($this->tenant->id, $this->kandy->id))->assertForbidden();
    }
    // Other tenant: real tenant id, with this tenant's header (refused), and the other tenant's header (token unknown there).
    $auth('owner', $ch($other->id, $otherBranch ?? $this->main->id))->assertForbidden();
    $auth('owner', $ch($other->id, $this->main->id))->assertForbidden();
    expect($auth('owner', $ch($this->tenant->id, $this->main->id), $other->slug)->status())->toBeIn([401, 403]);
    // A branch id that does not exist, and a malformed one.
    $auth('owner', $ch($this->tenant->id, ($this->uuid)()))->assertForbidden();
    $auth('owner', 'private-tenant.'.$this->tenant->id.'.branch.not-a-uuid.kitchen')->assertForbidden();
});
