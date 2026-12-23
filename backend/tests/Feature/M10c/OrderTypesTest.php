<?php

use App\Modules\Kitchen\KitchenEvent;
use App\Modules\Users\User;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

require_once __DIR__.'/../M10/QrSetup.php';

/** M10c c1 (docs/m10c-spec.md §c1): pickup/delivery, delivery fee, waiter assignment, list filters, QR reload. */
beforeEach(function () {
    qrSetup($this);
    Cache::flush();
    $this->order = ($this->seat)('T1');
    $this->o = "/branches/{$this->main->id}/orders";
    $this->uid = fn (string $who) => ($this->in)(fn () => User::query()->where('email', "{$who}@{$this->tenant->slug}.test")->value('id'));
    $this->audits = fn (string $action) => ($this->in)(fn () => DB::connection('tenant')->table('audit_logs')->where('action', $action)->get());
    $this->delivery = ['order_type' => 'delivery', 'customer_name' => 'Nimal', 'customer_phone' => '0771234567',
        'delivery_address' => '12 Galle Road, Colombo 3', 'delivery_fee' => '250.00'];
});

it('requires a contact for pickup, a contact and address for delivery, and no table for either', function () {
    $r = fn (array $b) => ($this->req)('cashier', 'POST', $this->o, $b);
    $r(['order_type' => 'pickup'])->assertStatus(422)->assertJsonValidationErrors(['customer_name', 'customer_phone'], 'error.details');
    $r(['order_type' => 'delivery', 'customer_name' => 'N', 'customer_phone' => '077'])->assertStatus(422)->assertJsonValidationErrors(['delivery_address'], 'error.details');
    $r(['order_type' => 'pickup', 'customer_name' => 'N', 'customer_phone' => '077', 'table_id' => $this->ids['T2']])->assertStatus(422)->assertJsonValidationErrors(['table_id'], 'error.details');
    $r(['order_type' => 'delivery', 'table_id' => $this->ids['T2']] + $this->delivery)->assertStatus(422)->assertJsonValidationErrors(['table_id'], 'error.details');
    $r(['order_type' => 'pickup', 'customer_name' => 'N', 'customer_phone' => '077', 'delivery_fee' => '10'])->assertStatus(422)->assertJsonValidationErrors(['delivery_fee'], 'error.details');
    $r(['order_type' => 'takeaway', 'pickup_at' => now()->addHour()->toIso8601String()])->assertStatus(422)->assertJsonValidationErrors(['pickup_at'], 'error.details');
    $r(['delivery_fee' => '-1'] + $this->delivery)->assertStatus(422)->assertJsonValidationErrors(['delivery_fee'], 'error.details');

    $p = $r(['order_type' => 'pickup', 'customer_name' => 'Nimal', 'customer_phone' => '0771234567', 'pickup_at' => '2026-12-23T18:30:00+05:30'])
        ->assertCreated()->assertJsonPath('data.order_type', 'pickup')->assertJsonPath('data.table', null)->json('data');
    expect($p['pickup_at'])->not->toBeNull();
    $r($this->delivery)->assertCreated()->assertJsonPath('data.delivery_address', '12 Galle Road, Colombo 3')->assertJsonPath('data.delivery_fee', '250.00');
    $r(['order_type' => 'takeaway'])->assertCreated();
});

it('puts the delivery fee on the bill untaxed, after tax', function () {
    [$o, $b] = ($this->billed)($this->delivery + ['lines' => [($this->teaLine)(2)]]);
    $plain = ($this->billed)(['order_type' => 'takeaway', 'lines' => [($this->teaLine)(2)]])[1];
    expect($b['delivery_fee'])->toBe('250.00')
        ->and($b['tax_total'])->toBe($plain['tax_total'])
        ->and((string) BigDecimal::of($b['grand_total'])->minus($plain['grand_total']))->toBe('250.00')
        ->and($b['balance_due'])->toBe($b['grand_total']);
    ($this->req)('cashier', 'POST', "/branches/{$this->main->id}/bills/{$b['id']}/payments", ['version' => $o['version'] + 1,
        'payments' => [['method' => 'cash', 'amount' => $b['grand_total']]]])->assertSuccessful();
});

it('lets an open delivery order change its fee and address, never a dine-in one', function () {
    $o = ($this->req)('cashier', 'POST', $this->o, $this->delivery + ['lines' => [($this->teaLine)()]])->assertCreated()->json('data');
    $u = ($this->req)('cashier', 'PATCH', "{$this->o}/{$o['id']}", ['version' => $o['version'], 'delivery_fee' => '300', 'delivery_address' => 'New road'])
        ->assertOk()->assertJsonPath('data.delivery_fee', '300.00')->json('data');
    expect((string) BigDecimal::of($u['grand_total'])->minus($o['grand_total']))->toBe('50.00');
    ($this->req)('cashier', 'PATCH', "{$this->o}/{$o['id']}", ['version' => $u['version'], 'delivery_address' => null])->assertStatus(422);
    ($this->req)('cashier', 'PATCH', "{$this->o}/{$this->order['id']}", ['version' => $this->order['version'], 'delivery_fee' => '5'])->assertStatus(422);
});

it('defaults the assignee to the opener or the table waiter', function () {
    $o = ($this->req)('cashier', 'POST', $this->o, ['order_type' => 'takeaway'])->assertCreated()->json('data');
    expect($o['assigned_user']['id'])->toBe(($this->uid)('cashier'));

    ($this->req)('manager', 'PATCH', "/branches/{$this->main->id}/tables/{$this->ids['T2']}", ['assigned_user_id' => ($this->uid)('kandy.manager')])->assertStatus(422);
    ($this->req)('manager', 'PATCH', "/branches/{$this->main->id}/tables/{$this->ids['T2']}", ['assigned_user_id' => ($this->uid)('manager')])->assertOk();
    $d = ($this->req)('cashier', 'POST', $this->o, ['order_type' => 'dine_in', 'table_id' => $this->ids['T2']])->assertCreated()->json('data');
    expect($d['assigned_user']['id'])->toBe(($this->uid)('manager'));
});

it('assigns with pos.order.assign only, inside the branch, and audits it', function () {
    $o = ($this->req)('cashier', 'POST', $this->o, ['order_type' => 'takeaway'])->assertCreated()->json('data');
    $u = "{$this->o}/{$o['id']}/assign";
    ($this->req)('cashier', 'PATCH', $u, ['version' => $o['version'], 'assigned_user_id' => ($this->uid)('manager')])->assertStatus(403);
    ($this->req)('kandy.manager', 'PATCH', $u, ['version' => $o['version'], 'assigned_user_id' => ($this->uid)('manager')])->assertStatus(403);
    ($this->req)('manager', 'PATCH', $u, ['version' => $o['version'], 'assigned_user_id' => ($this->uid)('kandy.manager')])
        ->assertStatus(422)->assertJsonValidationErrors(['assigned_user_id'], 'error.details');
    ($this->req)('manager', 'PATCH', $u, ['version' => $o['version'], 'assigned_user_id' => (string) Str::uuid()])->assertStatus(422);
    ($this->in)(fn () => User::query()->whereKey(($this->uid)('owner'))->update(['status' => 'disabled']));
    ($this->req)('manager', 'PATCH', $u, ['version' => $o['version'], 'assigned_user_id' => ($this->uid)('owner')])->assertStatus(422);

    $a = ($this->req)('manager', 'PATCH', $u, ['version' => $o['version'], 'assigned_user_id' => ($this->uid)('manager')])
        ->assertOk()->assertJsonPath('data.assigned_user.id', ($this->uid)('manager'))->json('data');
    expect(($this->audits)('order_assigned'))->toHaveCount(1);
    ($this->req)('manager', 'PATCH', $u, ['version' => $o['version'], 'assigned_user_id' => null])->assertStatus(409); // stale version
    ($this->req)('manager', 'PATCH', $u, ['version' => $a['version'], 'assigned_user_id' => null])->assertOk()->assertJsonPath('data.assigned_user', null);
});

it('filters the list by assignee and mine=1', function () {
    $mine = ($this->req)('cashier', 'POST', $this->o, ['order_type' => 'takeaway'])->assertCreated()->json('data');
    $mgr = ($this->req)('manager', 'POST', $this->o, ['order_type' => 'takeaway'])->assertCreated()->json('data');
    $ids = fn ($r) => collect($r->assertOk()->json('data'))->pluck('id')->all();
    expect($ids(($this->req)('cashier', 'GET', "{$this->o}?mine=1")))->toContain($mine['id'])->not->toContain($mgr['id'])
        ->and($ids(($this->req)('cashier', 'GET', "{$this->o}?assigned_user_id=".($this->uid)('manager'))))->toContain($mgr['id'])->not->toContain($mine['id']);
    ($this->req)('cashier', 'GET', "{$this->o}?assigned_user_id=nope")->assertStatus(422);
    ($this->req)('cashier', 'GET', "{$this->o}?order_type=delivery")->assertOk();
});

it('keeps phone and address out of broadcasts and audit logs', function () {
    Event::fake([KitchenEvent::class]);
    $o = ($this->req)('cashier', 'POST', $this->o, $this->delivery + ['lines' => [($this->teaLine)()]])->assertCreated()->json('data');
    ($this->req)('cashier', 'POST', "{$this->o}/{$o['id']}/send", ['version' => $o['version']]);
    ($this->req)('cashier', 'POST', "{$this->o}/{$o['id']}/bill", ['version' => $o['version']]);
    $payloads = json_encode(collect(Event::dispatched(KitchenEvent::class))->map(fn ($e) => $e[0]->broadcastWith())->all());
    $logs = json_encode(($this->in)(fn () => DB::connection('tenant')->table('audit_logs')->get()));
    foreach (['0771234567', 'Galle Road'] as $pii) {
        expect(str_contains($payloads, $pii))->toBeFalse()->and(str_contains($logs, $pii))->toBeFalse();
    }
});

it('returns the open session\'s own orders on a QR reload, nobody else\'s', function () {
    $tok = ($this->tokenFor)('T1')['token'];
    [$first, $c] = ($this->scan)($tok);
    expect($first->json('data.orders'))->toBe([]);
    $sent = ($this->submit)($tok, $c, [($this->qrLine)(), ($this->qrLine)(2)])->assertSuccessful()->json('data');

    $reload = ($this->pub)('GET', '/'.rawurlencode($tok), [], $c)->assertOk()->json('data.orders');
    expect($reload)->toHaveCount(1)->and($reload[0]['line_count'])->toBe(2)->and($reload[0]['status'])->toBe('pending')
        ->and(array_keys($reload[0]))->toBe(['id', 'status', 'line_count', 'created_at']);
    if (isset($sent['id'])) {
        expect($reload[0]['id'])->toBe($sent['id']);
    }
    [$other] = ($this->scan)($tok, '10.0.0.2'); // no cookie: a new session sees nothing
    expect($other->assertOk()->json('data.orders'))->toBe([]);
});
