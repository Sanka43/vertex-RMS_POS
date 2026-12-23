<?php

use App\Modules\Menu\MenuItem;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../M5/Setup.php';

/** M10c c4 (docs/m10c-spec.md §c4): hold / fire, target_minutes, KOT print count. */
beforeEach(fn () => m5Setup($this));

it('sends held tickets that stay off the active board until fired, then times from fire', function () {
    $o = ($this->open)([($this->kottuLine)()]);
    $sent = ($this->send)($o, 'cashier', ['hold' => true])->assertCreated();
    expect($sent->json('data.tickets.0.status'))->toBe('held');
    $id = $sent->json('data.tickets.0.id');

    expect(($this->tickets)()->json('data'))->toBe([]);
    $held = ($this->tickets)('?status=held')->json('data');
    expect($held)->toHaveCount(1)->and($held[0]['status'])->toBe('held')->and($held[0]['held_at'])->not->toBeNull()
        ->and($held[0]['fired_at'])->toBeNull();

    // Kitchen cannot work a held ticket.
    ($this->req)('kitchen', 'POST', "{$this->b}/kitchen/tickets/$id/bump")->assertStatus(409)->assertJsonPath('error.code', 'ticket_held');

    $this->travel(5)->minutes();
    $fired = ($this->req)('cashier', 'POST', "{$this->b}/kitchen/tickets/$id/fire")->assertOk()->json('data');
    expect($fired['status'])->toBe('new')->and($fired['fired_at'])->toBe($fired['received_at'])
        ->and($fired['received_at'])->not->toBe($held[0]['received_at']);
    expect(($this->tickets)()->json('data.0.id'))->toBe($id);
    ($this->req)('cashier', 'POST', "{$this->b}/kitchen/tickets/$id/fire")->assertStatus(409)->assertJsonPath('error.code', 'ticket_not_held');

    $events = ($this->in)(fn () => DB::connection('tenant')->table('kitchen_ticket_events')->where('ticket_id', $id)->orderBy('created_at')->pluck('event_type')->all());
    expect($events)->toBe(['sent', 'fired']);
    expect(($this->in)(fn () => DB::connection('tenant')->table('audit_logs')->where('action', 'kitchen_ticket.fired')->count()))->toBe(1);
});

it('filters the ticket list by order_id, together with status', function () {
    $a = ($this->open)([($this->kottuLine)()]);
    ($this->send)($a, 'cashier', ['hold' => true])->assertCreated();
    $b = ($this->open)([($this->kottuLine)()]);
    ($this->send)($b, 'cashier', ['hold' => true])->assertCreated();
    $c = ($this->open)([($this->kottuLine)()]);
    ($this->send)($c)->assertCreated();

    expect(($this->tickets)('?status=held')->json('data'))->toHaveCount(2);
    $onlyA = ($this->tickets)("?status=held&order_id={$a['id']}")->json('data');
    expect($onlyA)->toHaveCount(1)->and($onlyA[0]['order_id'])->toBe($a['id']);
    expect(($this->tickets)("?status=held&order_id={$c['id']}")->json('data'))->toBe([]);
    $onlyC = ($this->tickets)("?order_id={$c['id']}")->json('data');
    expect($onlyC)->toHaveCount(1)->and($onlyC[0]['order_id'])->toBe($c['id']);
    ($this->req)('kitchen', 'GET', "{$this->b}/kitchen/tickets?order_id=nope")->assertStatus(422);
});

it('holds only tickets that have not been started', function () {
    $o = ($this->open)([($this->kottuLine)()]);
    ($this->send)($o)->assertCreated();
    $t = ($this->tickets)()->json('data.0');

    ($this->req)('kitchen', 'POST', "{$this->b}/kitchen/tickets/{$t['id']}/hold")->assertOk()->assertJsonPath('data.status', 'held');
    ($this->req)('kitchen', 'POST', "{$this->b}/kitchen/tickets/{$t['id']}/hold")->assertStatus(409)->assertJsonPath('error.code', 'ticket_not_holdable');
    ($this->req)('cashier', 'POST', "{$this->b}/kitchen/tickets/{$t['id']}/fire")->assertOk();
    ($this->req)('kitchen', 'POST', "{$this->b}/kitchen/tickets/{$t['id']}/bump")->assertOk();
    ($this->req)('kitchen', 'POST', "{$this->b}/kitchen/tickets/{$t['id']}/hold")->assertStatus(409)->assertJsonPath('error.code', 'ticket_not_holdable');
    expect(($this->in)(fn () => DB::connection('tenant')->table('audit_logs')->where('action', 'kitchen_ticket.held')->count()))->toBe(1);
});

it('computes target_minutes from the slowest live item, else the late threshold', function () {
    $o = ($this->open)([($this->kottuLine)()]);
    ($this->send)($o)->assertCreated();
    expect(($this->tickets)()->json('data.0.target_minutes'))->toBe((int) config('rms.kds.late_minutes'));

    $item = ($this->req)('owner', 'PATCH', "/menu-items/{$this->ids['kottuItem']}", ['prep_minutes' => 18])->assertOk()->json('data');
    expect($item['prep_minutes'])->toBe(18);
    ($this->req)('owner', 'PATCH', "/menu-items/{$this->ids['kottuItem']}", ['prep_minutes' => 241])->assertUnprocessable();
    ($this->in)(fn () => MenuItem::query()->whereKey($this->ids['cheeseItem'])->update(['prep_minutes' => 25]));

    $o2 = ($this->open)([($this->kottuLine)(), ($this->line)('cheeseKottu')]);
    ($this->send)($o2)->assertCreated();
    $t = collect(($this->tickets)()->json('data'))->firstWhere('order_id', $o2['id']);
    expect($t['target_minutes'])->toBe(25)->and(collect($t['items'])->pluck('prep_minutes')->sort()->values()->all())->toBe([18, 25]);
});

it('counts KOT prints and enforces permissions and branch scope', function () {
    $o = ($this->open)([($this->kottuLine)()]);
    $id = ($this->send)($o, 'cashier', ['hold' => true])->assertCreated()->json('data.tickets.0.id');

    ($this->req)('cashier', 'POST', "{$this->b}/kitchen/tickets/$id/kot-printed")->assertOk()->assertJsonPath('data.kot_print_count', 1);
    ($this->req)('kitchen', 'POST', "{$this->b}/kitchen/tickets/$id/kot-printed")->assertOk()->assertJsonPath('data.kot_print_count', 2);
    $audit = ($this->in)(fn () => DB::connection('tenant')->table('audit_logs')->where('action', 'kitchen_ticket.kot_printed')->where('entity_id', $id)->orderByDesc('id')->get());
    expect($audit)->toHaveCount(2)->and(json_decode($audit->first()->new_values, true)['count'])->toBe(2);

    ($this->req)('kitchen', 'POST', "{$this->b}/kitchen/tickets/$id/fire")->assertForbidden();
    ($this->req)('kandy.manager', 'POST', "{$this->b}/kitchen/tickets/$id/fire")->assertForbidden();
    ($this->req)('kandy.manager', 'POST', "/branches/{$this->kandy->id}/kitchen/tickets/$id/fire")->assertNotFound();
    ($this->req)('kandy.manager', 'POST', "/branches/{$this->kandy->id}/kitchen/tickets/$id/kot-printed")->assertNotFound();
    ($this->req)('cashier', 'POST', "{$this->b}/kitchen/tickets/$id/fire")->assertOk();
    ($this->req)('cashier', 'POST', "{$this->b}/kitchen/tickets/$id/hold")->assertForbidden();
});
