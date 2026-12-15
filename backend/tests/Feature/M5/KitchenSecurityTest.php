<?php

use App\Modules\Menu\MenuItem;
use App\Modules\Pos\Order;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

require_once __DIR__.'/Setup.php';

beforeEach(fn () => m5Setup($this));

it('rejects routing archived items, unknown items and archived stations', function () {
    $grill = ($this->station)('Grill', 'GRILL');
    $put = fn (string $station, array $ids) => ($this->req)('manager', 'PUT', "{$this->b}/kitchen/stations/$station/items", ['menu_item_ids' => $ids]);

    ($this->in)(fn () => MenuItem::query()->whereKey($this->ids['limeItem'])->update(['archived_at' => now()]));
    $put($grill['id'], [$this->ids['limeItem']])->assertUnprocessable();
    $put($grill['id'], [(string) Str::uuid()])->assertUnprocessable();

    ($this->req)('manager', 'POST', "{$this->b}/kitchen/stations/{$grill['id']}/archive")->assertOk();
    $put($grill['id'], [$this->ids['cheeseItem']])->assertStatus(422)->assertJsonPath('error.code', 'station_archived');
    expect(($this->req)('kitchen', 'GET', "{$this->b}/kitchen/routes")->json('data.routes'))->toBe([]);
});

it('locks the order before the ticket on KDS writes, and 404s unknown tickets', function () {
    $o = ($this->open)([($this->kottuLine)()]);
    ($this->send)($o)->assertCreated();
    $ticket = ($this->tickets)()->json('data.0');

    // Lock order: the bump must take the order row lock, so it shows up as a row lock on orders.
    $locks = collect();
    Event::listen(QueryExecuted::class, fn (QueryExecuted $e) => str_contains($e->sql, 'for update') ? $locks->push($e->sql) : null);
    ($this->req)('kitchen', 'POST', "{$this->b}/kitchen/tickets/{$ticket['id']}/bump")->assertOk();
    $sql = $locks->values();
    expect($sql->first())->toContain('"orders"');
    expect($sql->search(fn ($q) => str_contains($q, '"orders"')))->toBeLessThan($sql->search(fn ($q) => str_contains($q, '"kitchen_tickets"')));

    $missing = (string) Str::uuid();
    ($this->req)('kitchen', 'POST', "{$this->b}/kitchen/tickets/$missing/bump")->assertNotFound();
    ($this->req)('kitchen', 'PATCH', "{$this->b}/kitchen/tickets/$missing/priority", ['priority' => 'rush'])->assertNotFound();
    expect(($this->in)(fn () => Order::query()->whereKey($o['id'])->value('status')))->toBe('open');
});
