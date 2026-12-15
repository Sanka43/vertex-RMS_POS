<?php

use App\Modules\Kitchen\KitchenStation;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Setup.php';

beforeEach(fn () => m5Setup($this));

it('routes items to stations, falls back to the default, and serves non-kitchen lines (spec 6.1)', function () {
    $grill = ($this->station)('Grill', 'grill');
    expect($grill['station_code'])->toBe('GRILL')->and($grill['settings'])->toBe(['warn_minutes' => 10, 'late_minutes' => 20, 'recall_minutes' => 30]);
    $bar = ($this->station)('Bar', 'BAR');
    ($this->req)('manager', 'PUT', "{$this->b}/kitchen/stations/{$grill['id']}/items", ['menu_item_ids' => [$this->ids['kottuItem']]])->assertOk();
    ($this->req)('manager', 'PUT', "{$this->b}/kitchen/stations/{$bar['id']}/items", ['menu_item_ids' => [$this->ids['limeItem']]])->assertOk();
    ($this->req)('manager', 'POST', "{$this->b}/kitchen/stations/{$bar['id']}/archive")->assertOk();

    $routes = ($this->req)('cashier', 'GET', "{$this->b}/kitchen/routes")->assertOk()->json('data');
    $default = $routes['default_station_id'];
    expect(collect($routes['routes'])->pluck('station_name', 'menu_item_id')->all())
        ->toBe([$this->ids['kottuItem'] => 'Grill', $this->ids['limeItem'] => 'Bar']);

    $o = ($this->open)([($this->kottuLine)(), ($this->line)('cheeseKottu'), ($this->line)('limeJuice'), ($this->teaLine)()]);
    $sent = ($this->send)($o)->assertCreated()->json('data');
    expect($sent['tickets'])->toHaveCount(2)->and($sent['order_version'])->toBe($o['version'] + 1);
    $byStation = collect($sent['tickets'])->keyBy('station_id');
    expect($byStation[$grill['id']]['item_count'])->toBe(1)->and($byStation[$default]['item_count'])->toBe(2);
    expect(collect($sent['lines'])->pluck('kitchen_status')->all())->toBe(['sent', 'sent', 'sent', 'served']);

    $tickets = ($this->tickets)()->json('data');
    expect(collect($tickets)->pluck('ticket_number')->unique()->all())->toBe([1])
        ->and(collect($tickets)->flatMap(fn ($t) => collect($t['items'])->pluck('item_name'))->sort()->values()->all())
        ->toBe(['Cheese Kottu', 'Chicken Kottu', 'Fresh Lime Juice']);
    $kottu = collect($tickets)->firstWhere('station_id', $grill['id'])['items'][0];
    expect($kottu['modifiers'])->toBe([['group_name' => 'Spice level', 'option_name' => 'Mild'], ['group_name' => 'Extras', 'option_name' => 'Extra egg']])
        ->and(json_encode($tickets))->not->toContain('price')->not->toContain('total');

    $lines = collect(($this->order)($o['id'])['lines'])->keyBy('item_name');
    expect($lines['Chicken Kottu']['station_name'])->toBe('Grill')->and($lines['Fresh Lime Juice']['station_name'])->toBe('Kitchen')
        ->and($lines['Ceylon Tea']['kitchen_status'])->toBe('served')->and($lines['Ceylon Tea']['station_name'])->toBeNull()
        ->and($lines['Chicken Kottu']['kitchen_updated_at'])->not->toBeNull();
});

it('numbers send batches per branch per day and only sends new lines (spec 6.2)', function () {
    $o = ($this->open)([($this->kottuLine)()]);
    $first = ($this->send)($o)->assertCreated()->json('data');
    ($this->send)($o)->assertStatus(409)->assertJsonPath('error.code', 'order_version_conflict');
    $o = ($this->order)($o['id']);
    ($this->send)($o)->assertStatus(422)->assertJsonPath('error.code', 'nothing_to_send');

    $o = ($this->req)('cashier', 'POST', "{$this->b}/orders/{$o['id']}/lines", ['version' => $o['version'], 'lines' => [($this->line)('cheeseKottu')]])->assertCreated()->json('data');
    $key = ($this->uuid)();
    $second = ($this->send)($o, 'cashier', [])->assertCreated()->json('data');
    expect([$first['ticket_number'], $second['ticket_number']])->toBe([1, 2])->and($second['tickets'][0]['item_count'])->toBe(1);

    // Idempotent replay of a send.
    $o2 = ($this->open)([($this->line)('limeJuice')]);
    $a = ($this->req)('cashier', 'POST', "{$this->b}/orders/{$o2['id']}/send", ['version' => $o2['version']], ['Idempotency-Key' => $key])->assertCreated();
    ($this->req)('cashier', 'POST', "{$this->b}/orders/{$o2['id']}/send", ['version' => $o2['version']], ['Idempotency-Key' => $key])
        ->assertCreated()->assertHeader('Idempotent-Replayed', 'true')->assertJsonPath('data.ticket_number', $a->json('data.ticket_number'));
    expect($a->json('data.ticket_number'))->toBe(3);

    // KANDY has its own sequence.
    $k = ($this->req)('kandy.manager', 'POST', "/branches/{$this->kandy->id}/orders", ['order_type' => 'takeaway', 'lines' => [($this->kottuLine)()]])->assertCreated()->json('data');
    ($this->req)('kandy.manager', 'POST', "/branches/{$this->kandy->id}/orders/{$k['id']}/send", ['version' => $k['version']])->assertCreated()->assertJsonPath('data.ticket_number', 1);

    // A new business day restarts at 1.
    $this->travel(1)->days();
    $this->tokens = [];
    $o3 = ($this->open)([($this->kottuLine)()]);
    ($this->send)($o3)->assertCreated()->assertJsonPath('data.ticket_number', 1);

    // Cancelled orders cannot be sent; billing sends pending lines automatically.
    $o4 = ($this->open)([($this->kottuLine)()]);
    $c = ($this->req)('manager', 'POST', "{$this->b}/orders/{$o4['id']}/cancel", ['version' => $o4['version'], 'reason' => 'Mistake'])->assertOk()->json('data');
    ($this->send)($c)->assertStatus(422)->assertJsonPath('error.code', 'order_not_sendable');
    $o5 = ($this->open)([($this->kottuLine)()]);
    ($this->req)('cashier', 'POST', "{$this->b}/orders/{$o5['id']}/bill", ['version' => $o5['version']])->assertCreated();
    expect(($this->order)($o5['id'])['lines'][0]['kitchen_status'])->toBe('sent')
        ->and(collect(($this->tickets)()->json('data'))->pluck('order_id'))->toContain($o5['id']);
});

it('maps bumps and recalls to order lines and derives the ticket status (spec 6.3)', function () {
    $o = ($this->open)([($this->kottuLine)(), ($this->line)('cheeseKottu')]);
    ($this->send)($o)->assertCreated();
    $ticket = ($this->tickets)()->json('data.0');
    [$a, $b] = $ticket['items'];
    $u = "{$this->b}/kitchen";
    $line = fn ($item) => collect(($this->order)($o['id'])['lines'])->firstWhere('id', $item['order_line_id'])['kitchen_status'];
    expect($ticket['status'])->toBe('new')->and($line($a))->toBe('sent');

    $t = ($this->req)('kitchen', 'POST', "$u/ticket-items/{$a['id']}/bump", ['from_status' => 'pending'])->assertOk()->json('data');
    expect($t['status'])->toBe('in_progress')->and($t['items'][0]['status'])->toBe('preparing')->and($t['items'][0]['started_at'])->not->toBeNull()
        ->and($line($a))->toBe('preparing');

    $t = ($this->req)('kitchen', 'POST', "$u/tickets/{$ticket['id']}/bump")->assertOk()->json('data'); // only the lowest (b) moves
    expect(collect($t['items'])->pluck('status')->all())->toBe(['preparing', 'preparing']);
    $t = ($this->req)('kitchen', 'POST', "$u/tickets/{$ticket['id']}/bump")->assertOk()->json('data');
    expect($t['status'])->toBe('ready')->and($line($b))->toBe('ready');
    $t = ($this->req)('kitchen', 'POST', "$u/tickets/{$ticket['id']}/bump")->assertOk()->json('data');
    expect($t['status'])->toBe('completed')->and($t['completed_at'])->not->toBeNull()->and($line($a))->toBe('served');
    ($this->req)('kitchen', 'POST', "$u/tickets/{$ticket['id']}/bump")->assertStatus(422)->assertJsonPath('error.code', 'invalid_kitchen_transition');

    $t = ($this->req)('kitchen', 'POST', "$u/ticket-items/{$a['id']}/recall", ['from_status' => 'served'])->assertOk()->json('data');
    expect($t['status'])->toBe('ready')->and($t['completed_at'])->toBeNull()->and($t['items'][0]['served_at'])->toBeNull()->and($line($a))->toBe('ready');

    // Rush toggle sorts first and is a ticket event.
    $o2 = ($this->open)([($this->line)('limeJuice')]);
    ($this->send)($o2)->assertCreated();
    $rush = collect(($this->tickets)()->json('data'))->firstWhere('order_id', $o2['id']);
    ($this->req)('kitchen', 'PATCH', "$u/tickets/{$rush['id']}/priority", ['priority' => 'rush'])->assertOk()->assertJsonPath('data.priority', 'rush');
    expect(($this->tickets)()->json('data.0.id'))->toBe($rush['id']);
});

it('cancels kitchen items on void and order cancel, except served ones (spec 6.4)', function () {
    $o = ($this->open)([($this->kottuLine)(), ($this->line)('cheeseKottu'), ($this->line)('limeJuice')]);
    ($this->send)($o)->assertCreated();
    $items = collect(($this->tickets)()->json('data.0.items'));
    $served = $items[1];
    foreach (['pending', 'preparing', 'ready'] as $from) {
        ($this->req)('kitchen', 'POST', "{$this->b}/kitchen/ticket-items/{$served['id']}/bump", ['from_status' => $from])->assertOk();
    }
    $o = ($this->order)($o['id']);
    $o = ($this->req)('cashier', 'POST', "{$this->b}/orders/{$o['id']}/lines/{$items[0]['order_line_id']}/void", ['version' => $o['version'], 'reason' => 'Wrong item'])->assertOk()->json('data');
    $o = ($this->req)('cashier', 'POST', "{$this->b}/orders/{$o['id']}/lines/{$served['order_line_id']}/void", ['version' => $o['version'], 'reason' => 'Changed mind'])->assertOk()->json('data');
    $t = ($this->tickets)()->json('data.0');
    expect(collect($t['items'])->pluck('status')->all())->toBe(['cancelled', 'served', 'pending'])->and($t['items'][0]['cancelled_at'])->not->toBeNull();
    expect(collect($o['lines'])->pluck('kitchen_status')->all())->toBe(['cancelled', 'served', 'sent']);
    ($this->req)('kitchen', 'POST', "{$this->b}/kitchen/ticket-items/{$items[0]['id']}/bump", ['from_status' => 'cancelled'])->assertStatus(422);

    ($this->req)('manager', 'POST', "{$this->b}/orders/{$o['id']}/cancel", ['version' => $o['version'], 'reason' => 'Customer left'])->assertOk();
    $t = ($this->req)('kitchen', 'GET', "{$this->b}/kitchen/tickets/{$t['id']}")->assertOk()->json('data');
    expect(collect($t['items'])->pluck('status')->all())->toBe(['cancelled', 'served', 'cancelled'])->and($t['status'])->toBe('completed');

    $o2 = ($this->open)([($this->kottuLine)()]);
    ($this->send)($o2)->assertCreated();
    ($this->req)('manager', 'POST', "{$this->b}/orders/{$o2['id']}/cancel", ['version' => $o2['version'] + 1, 'reason' => 'Customer left'])->assertOk();
    expect(($this->tickets)('?status=cancelled')->json('data.0.status'))->toBe('cancelled');
});

it('rejects stale from_status with 409 and late recalls with 422 (spec 6.5)', function () {
    $o = ($this->open)([($this->kottuLine)()]);
    ($this->send)($o)->assertCreated();
    $item = ($this->tickets)()->json('data.0.items.0');
    $u = "{$this->b}/kitchen/ticket-items/{$item['id']}";
    ($this->req)('kitchen', 'POST', "$u/bump", ['from_status' => 'pending'])->assertOk();
    ($this->req)('manager', 'POST', "$u/bump", ['from_status' => 'pending'])->assertStatus(409)->assertJsonPath('error.code', 'kitchen_status_conflict');
    ($this->req)('kitchen', 'POST', "$u/recall", ['from_status' => 'nope'])->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    $this->travel(31)->minutes();
    $this->tokens = [];
    ($this->req)('kitchen', 'POST', "$u/recall", ['from_status' => 'preparing'])->assertStatus(422)->assertJsonPath('error.code', 'recall_window_expired');
    ($this->req)('kitchen', 'POST', "$u/bump", ['from_status' => 'preparing'])->assertOk();
    ($this->req)('kitchen', 'POST', "$u/recall", ['from_status' => 'ready'])->assertOk()->assertJsonPath('data.items.0.status', 'preparing');
});

it('manages stations: default moves, archive rules, validation (spec 5.1)', function () {
    $list = ($this->req)('cashier', 'GET', "{$this->b}/kitchen/stations")->assertOk()->json('data');
    expect($list)->toHaveCount(1)->and($list[0])->toMatchArray(['name' => 'Kitchen', 'station_code' => 'MAIN', 'is_default' => true]);
    $old = $list[0]['id'];
    ($this->req)('manager', 'POST', "{$this->b}/kitchen/stations/$old/archive")->assertStatus(422)->assertJsonPath('error.code', 'default_station_required');
    ($this->req)('manager', 'PATCH', "{$this->b}/kitchen/stations/$old", ['is_default' => false])->assertStatus(422)->assertJsonPath('error.code', 'default_station_required');
    ($this->req)('manager', 'POST', "{$this->b}/kitchen/stations", ['name' => 'kitchen', 'station_code' => 'K2'])->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    ($this->req)('manager', 'POST', "{$this->b}/kitchen/stations", ['name' => 'Pastry', 'station_code' => 'main'])->assertStatus(422);
    ($this->req)('manager', 'POST', "{$this->b}/kitchen/stations", ['name' => 'Pastry', 'station_code' => 'bad code'])->assertStatus(422);

    $grill = ($this->station)('Grill', 'GRILL');
    ($this->req)('manager', 'PATCH', "{$this->b}/kitchen/stations/{$grill['id']}", ['is_default' => true])->assertOk()->assertJsonPath('data.is_default', true);
    expect(($this->in)(fn () => KitchenStation::query()->where('branch_id', $this->main->id)->where('is_default', true)->pluck('id')->all()))->toBe([$grill['id']]);

    $bar = ($this->station)('Bar', 'BAR');
    ($this->req)('manager', 'POST', "{$this->b}/kitchen/stations/{$bar['id']}/archive")->assertOk();
    ($this->req)('manager', 'PATCH', "{$this->b}/kitchen/stations/{$bar['id']}", ['is_default' => true])->assertStatus(422)->assertJsonPath('error.code', 'station_archived');
    ($this->req)('manager', 'PUT', "{$this->b}/kitchen/stations/{$bar['id']}/items", ['menu_item_ids' => []])->assertStatus(422)->assertJsonPath('error.code', 'station_archived');
    expect(($this->req)('manager', 'GET', "{$this->b}/kitchen/stations?include_archived=1")->json('data'))->toHaveCount(3)
        ->and(($this->req)('cashier', 'GET', "{$this->b}/kitchen/stations?include_archived=1")->json('data'))->toHaveCount(2);
    ($this->req)('manager', 'POST', "{$this->b}/kitchen/stations/{$bar['id']}/restore")->assertOk()->assertJsonPath('data.archived_at', null);

    // Routing: other business's items / unknown ids are 422; moving an item between stations.
    ($this->req)('manager', 'PUT', "{$this->b}/kitchen/stations/{$bar['id']}/items", ['menu_item_ids' => [($this->uuid)()]])->assertStatus(422);
    ($this->req)('manager', 'PUT', "{$this->b}/kitchen/stations/{$bar['id']}/items", ['menu_item_ids' => [$this->ids['limeItem']]])->assertOk();
    ($this->req)('manager', 'PUT', "{$this->b}/kitchen/stations/$old/items", ['menu_item_ids' => [$this->ids['limeItem']]])
        ->assertOk()->assertJsonPath('data.menu_item_ids', [$this->ids['limeItem']]);
    expect(($this->req)('manager', 'GET', "{$this->b}/kitchen/stations")->json('data'))->each->toHaveKey('item_count');
    $counts = collect(($this->req)('manager', 'GET', "{$this->b}/kitchen/stations")->json('data'))->pluck('item_count', 'id');
    expect($counts[$old])->toBe(1)->and($counts[$bar['id']])->toBe(0);
});

it('gives a newly created branch its default station', function () {
    $branch = ($this->req)('owner', 'POST', '/branches', ['business_id' => $this->biz, 'name' => 'Galle', 'branch_code' => 'GALLE'])->assertCreated()->json('data');
    $stations = ($this->req)('owner', 'GET', "/branches/{$branch['id']}/kitchen/stations")->assertOk()->json('data');
    expect($stations)->toHaveCount(1)->and($stations[0])->toMatchArray(['station_code' => 'MAIN', 'is_default' => true]);
    expect(($this->in)(fn () => DB::connection('tenant')->table('kitchen_stations')->where('branch_id', $branch['id'])->count()))->toBe(1);
});
