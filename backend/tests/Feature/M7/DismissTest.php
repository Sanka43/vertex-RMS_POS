<?php

use App\Modules\Pos\Order;
use App\Modules\Pos\Payment;
use App\Modules\Sync\SyncEvent;
use App\Modules\Users\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/Setup.php';

/** M7 carried-over POS "Dismiss" for rejected offline events (docs/m7-spec.md + amendments). */
beforeEach(function () {
    m7Setup($this);
    $this->dev = fn (string $who) => ($this->req)($who, 'POST', '/sync/devices', ['branch_id' => $this->main->id, 'name' => $who])->assertCreated()->json('data.device_id');
    $this->ev = fn (string $type, array $p, string $who = 'cashier') => ['event_uuid' => (string) Str::uuid(), 'event_type' => $type, 'occurred_at' => now()->toIso8601String(),
        'payload' => $p, 'user_id' => ($this->in)(fn () => User::query()->where('email', "{$who}@{$this->tenant->slug}.test")->value('id'))];
    /** Push one event that the server rejects (cash for an order that does not exist); returns its uuid. */
    $this->rejected = function (string $who = 'cashier', string $type = 'payment.cash') {
        $e = ($this->ev)($type, ['client_order_id' => (string) Str::uuid(), 'amount' => '10.00', 'tendered' => '10.00', 'grand_total' => '10.00'], $who);
        $r = ($this->req)($who, 'POST', '/sync/push', ['device_id' => ($this->dev)($who), 'events' => [$e]])->assertOk()->json('data.results.0');
        expect($r['status'])->toBe('rejected');

        return $e['event_uuid'];
    };
    $this->dismiss = fn (string $who, string $uuid, array $body = []) => ($this->req)($who, 'POST', "/sync/events/{$uuid}/dismiss", $body);
});

it('lets the cashier dismiss their own rejected event, requires a reason for cash, and is idempotent and audited', function () {
    $uuid = ($this->rejected)();
    ($this->dismiss)('cashier', $uuid)->assertStatus(422)->assertJsonPath('error.code', 'reason_required');
    $before = ($this->in)(fn () => [Order::query()->count(), Payment::query()->count()]);

    ($this->dismiss)('cashier', $uuid, ['reason' => 'Paid by card later'])->assertOk()->assertJsonPath('data.dismiss_reason', 'Paid by card later');
    ($this->dismiss)('cashier', $uuid)->assertOk();

    expect(($this->in)(fn () => [Order::query()->count(), Payment::query()->count()]))->toBe($before)
        ->and(($this->in)(fn () => SyncEvent::query()->where('event_uuid', $uuid)->value('dismissed_at')))->not->toBeNull()
        ->and(($this->in)(fn () => DB::connection('tenant')->table('audit_logs')->where('action', 'sync.event_dismissed')->count()))->toBe(1);
});

it('hides other cashiers events with 404, lets a manager dismiss any in the branch, and 404s unknown events', function () {
    $uuid = ($this->rejected)('cashier', 'order.item_added');
    ($this->in)(fn () => User::query()->where('email', "cashier@{$this->tenant->slug}.test")->first()); // noop: owner is the pusher
    ($this->dismiss)('kandy.manager', $uuid)->assertNotFound();
    ($this->dismiss)('kitchen', $uuid)->assertForbidden();
    ($this->dismiss)('manager', $uuid)->assertOk();
    ($this->dismiss)('manager', (string) Str::uuid())->assertNotFound();
});

it('refuses to dismiss an event that is not rejected', function () {
    $c = (string) Str::uuid();
    $e = ($this->ev)('order.created', ['client_order_id' => $c, 'branch_id' => $this->main->id, 'order_type' => 'takeaway']);
    ($this->req)('cashier', 'POST', '/sync/push', ['device_id' => ($this->dev)('cashier'), 'events' => [$e]])->assertOk();
    ($this->dismiss)('cashier', $e['event_uuid'])->assertStatus(409)->assertJsonPath('error.code', 'event_not_dismissable');
});
