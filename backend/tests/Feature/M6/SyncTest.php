<?php

use App\Modules\Menu\ItemVariant;
use App\Modules\Pos\Order;
use App\Modules\Pos\Payment;
use App\Modules\Pos\Shift;
use App\Modules\Sync\SyncConflict;
use App\Modules\Users\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../M4/Setup.php';

/** M6 offline sync API (docs/m6-spec.md, spec §8). Tea has no taxes here, so a sale total is price × quantity. */
beforeEach(function () {
    m4Setup($this);
    ($this->unlinkTaxes)($this->ids['teaItem']);
    $this->teaPrice = ($this->in)(fn () => ItemVariant::query()->whereKey($this->ids['tea'])->value('base_price'));
    $this->device = fn (string $who = 'cashier', ?string $branch = null) => ($this->req)($who, 'POST', '/sync/devices', ['branch_id' => $branch ?? $this->main->id, 'name' => 'Till 1'])
        ->assertCreated()->json('data.device_id');
    $this->ev = fn (string $type, array $payload) => ['event_uuid' => (string) Str::uuid(), 'event_type' => $type, 'occurred_at' => now()->toIso8601String(), 'payload' => $payload];
    /** A full offline tea sale: created, item added, cash payment. */
    $this->sale = function (int $qty = 2, ?string $unit = null, ?string $paid = null) {
        $c = (string) Str::uuid();
        $unit ??= $this->teaPrice;
        $total = number_format((float) $unit * $qty, 2, '.', '');
        $paid ??= $total;

        return [$c, [
            ($this->ev)('order.created', ['client_order_id' => $c, 'branch_id' => $this->main->id, 'order_type' => 'takeaway', 'tax_total' => '0.00', 'grand_total' => $paid]),
            ($this->ev)('order.item_added', ['client_order_id' => $c, 'client_line_id' => (string) Str::uuid(), 'menu_item_id' => $this->ids['teaItem'], 'variant_id' => $this->ids['tea'], 'quantity' => $qty, 'unit_price' => $unit]),
            ($this->ev)('payment.cash', ['client_order_id' => $c, 'amount' => $paid, 'tendered' => '5000.00', 'tax_total' => '0.00', 'grand_total' => $paid]),
        ]];
    };
    $this->uid = fn (string $who) => ($this->in)(fn () => User::query()->where('email', "{$who}@{$this->tenant->slug}.test")->value('id'));
    /** Push as $who; events without a user_id key are stamped with $who's id, as the POS client does. */
    $this->push = fn (string $device, array $events, string $who = 'cashier') => ($this->req)($who, 'POST', '/sync/push', ['device_id' => $device,
        'events' => array_map(fn ($e) => array_key_exists('user_id', $e) ? $e : $e + ['user_id' => ($this->uid)($who)], $events)]);
    $this->statuses = fn ($res) => collect($res->assertOk()->json('data.results'))->pluck('status')->all();
});

it('pulls a branch snapshot with menu, active tax profiles, tables and cash-only payment methods', function () {
    $d = ($this->device)();
    $data = ($this->req)('cashier', 'GET', '/sync/pull', ['device_id' => $d])->assertOk()->json('data');
    expect($data['branch_id'])->toBe($this->main->id)
        ->and($data['menu']['categories'])->not->toBeEmpty()
        ->and($data['payment_methods'])->toBe(['cash'])
        ->and($data['cursor'])->toBeString()
        ->and(collect($data['tax_profiles'])->every(fn ($p) => $p['is_active'] === true))->toBeTrue()
        ->and(collect($data['tables'])->pluck('id'))->toContain($this->ids['T1']);
});

it('applies an offline cash sale in order and records the payment as offline with device and shift', function () {
    $d = ($this->device)();
    [$c, $events] = ($this->sale)();
    $shift = (string) Str::uuid();
    $events[2]['payload']['shift_id'] = $shift;
    expect(($this->statuses)(($this->push)($d, $events)))->toBe(['accepted', 'accepted', 'accepted']);

    [$order, $payment] = ($this->in)(fn () => [Order::query()->where('client_order_id', $c)->first(), Payment::query()->latest('created_at')->first()]);
    expect($order->status)->toBe('paid')
        // M10 decision 6: the device's shift id is not trusted; the payment joins the user's shift open at that time.
        ->and([$payment->method, $payment->is_offline, $payment->device_id])->toBe(['cash', true, $d])
        ->and($payment->shift_id)->not->toBe($shift)
        ->and($payment->shift_id)->toBe(($this->in)(fn () => Shift::query()->where('user_id', $payment->received_by)->where('status', 'open')->value('id')));
});

it('returns the original result for a duplicate push and rejects a reused event id with a different body', function () {
    $d = ($this->device)();
    [$c, $events] = ($this->sale)();
    $first = ($this->push)($d, $events)->json('data.results');
    $again = ($this->push)($d, $events)->assertOk()->json('data.results');
    expect(collect($again)->pluck('status')->unique()->all())->toBe(['duplicate'])
        ->and(collect($again)->pluck('server_id')->all())->toBe(collect($first)->pluck('server_id')->all())
        ->and(($this->in)(fn () => Order::query()->where('client_order_id', $c)->count()))->toBe(1)
        ->and(($this->in)(fn () => Payment::query()->count()))->toBe(1);

    $tampered = $events[1];
    $tampered['payload']['quantity'] = 9;
    expect(($this->push)($d, [$tampered])->json('data.results.0'))
        ->toMatchArray(['status' => 'rejected', 'error_code' => 'idempotency_mismatch']);
});

it('rejects only the failing event and its own consequences, and keeps other orders in the batch (partial failure)', function () {
    $d = ($this->device)();
    [, $bad] = ($this->sale)();
    $bad[1]['payload']['variant_id'] = (string) Str::uuid(); // unknown variant
    [$okId, $ok] = ($this->sale)(1);
    $res = ($this->push)($d, [...$bad, ...$ok])->assertOk()->json('data.results');

    expect(collect($res)->pluck('status')->all())->toBe(['accepted', 'rejected', 'rejected', 'accepted', 'accepted', 'accepted'])
        ->and(collect($res)->pluck('error_code')->all())->toBe([null, 'validation_failed', 'order_not_billable', null, null, null])
        ->and(($this->in)(fn () => Order::query()->where('client_order_id', $okId)->value('status')))->toBe('paid');
});

it('rejects an event whose order was never created (ordering)', function () {
    $d = ($this->device)();
    [, $events] = ($this->sale)();
    expect(collect(($this->push)($d, [$events[1]])->json('data.results.0')))->toMatchArray(['status' => 'rejected', 'error_code' => 'dependency_failed']);
});

it('bills the server price when the price changed offline and holds the cash for a manager', function () {
    $d = ($this->device)();
    $old = number_format((float) $this->teaPrice - 10, 2, '.', '');
    [$c, $events] = ($this->sale)(2, $old);
    $res = ($this->push)($d, $events)->json('data.results');

    expect(collect($res)->pluck('status')->all())->toBe(['accepted', 'conflict', 'conflict'])
        ->and($res[1]['conflict']['conflict_type'])->toBe('price_changed')
        ->and($res[1]['conflict']['server_version']['unit_price'])->toBe($this->teaPrice)
        ->and($res[2]['conflict']['conflict_type'])->toBe('total_mismatch');
    $order = ($this->in)(fn () => Order::query()->where('client_order_id', $c)->first());
    expect($order->status)->toBe('billed')->and(($this->in)(fn () => Payment::query()->count()))->toBe(0);

    // Manager accepts: the cash is recorded at the server balance, offline, and the order is paid.
    $list = ($this->req)('manager', 'GET', '/sync/conflicts', ['status' => 'open'])->assertOk()->json('data');
    expect($list)->toHaveCount(2)->and($list[0]['device']['name'])->toBe('Till 1');
    $hold = collect($list)->firstWhere('conflict_type', 'total_mismatch');
    ($this->req)('cashier', 'POST', "/sync/conflicts/{$hold['id']}/resolve", ['action' => 'accept'])->assertForbidden();
    ($this->req)('manager', 'POST', "/sync/conflicts/{$hold['id']}/resolve", ['action' => 'accept'])->assertOk()->assertJsonPath('data.resolution_status', 'accepted');
    ($this->req)('manager', 'POST', "/sync/conflicts/{$hold['id']}/resolve", ['action' => 'void'])->assertStatus(409);

    $payment = ($this->in)(fn () => Payment::query()->first());
    expect([$payment->amount, $payment->is_offline, $payment->device_id])->toBe([number_format((float) $this->teaPrice * 2, 2, '.', ''), true, $d])
        ->and(($this->in)(fn () => Order::query()->whereKey($order->id)->value('status')))->toBe('paid')
        ->and(($this->in)(fn () => DB::connection('tenant')->table('audit_logs')->where('action', 'conflict_resolved')->count()))->toBe(1);
});

it('records a version conflict when the order was changed online, and does not apply the event', function () {
    $d = ($this->device)();
    [$c, $events] = ($this->sale)();
    ($this->push)($d, [$events[0]])->assertOk();
    $order = ($this->in)(fn () => Order::query()->where('client_order_id', $c)->first());
    ($this->req)('cashier', 'PATCH', "/branches/{$this->main->id}/orders/{$order->id}", ['version' => $order->version, 'note' => 'edited online'])->assertOk();

    $res = ($this->push)($d, [$events[1], $events[2]])->json('data.results');
    expect(collect($res)->pluck('status')->all())->toBe(['conflict', 'rejected'])
        ->and($res[0]['conflict']['conflict_type'])->toBe('version_conflict')
        ->and($res[1]['error_code'])->toBe('dependency_failed')
        ->and(($this->in)(fn () => DB::connection('tenant')->table('order_lines')->where('order_id', $order->id)->count()))->toBe(0);
});

it('takes cash only offline', function () {
    $d = ($this->device)();
    [$c, $events] = ($this->sale)();
    $card = ($this->ev)('payment.card', ['client_order_id' => $c, 'amount' => '10.00', 'reference' => 'X1']);
    $res = ($this->push)($d, [$events[0], $events[1], $card])->json('data.results');
    expect($res[2])->toMatchArray(['status' => 'rejected', 'error_code' => 'cash_only_offline']);
});

it('refuses the whole push for a revoked device or a user without offline permission', function () {
    $d = ($this->device)();
    [, $events] = ($this->sale)();
    ($this->req)('kitchen', 'POST', '/sync/push', ['device_id' => $d, 'events' => $events])->assertForbidden();
    ($this->req)('cashier', 'DELETE', "/sync/devices/{$d}")->assertOk();
    ($this->push)($d, $events)->assertForbidden();
    ($this->req)('cashier', 'GET', '/sync/pull', ['device_id' => $d])->assertForbidden();
    expect(($this->in)(fn () => Order::query()->count()))->toBe(0);
});

it('keeps devices and conflicts inside the branch scope', function () {
    // MAIN cashier cannot register a KANDY device; KANDY manager cannot see or resolve MAIN conflicts.
    ($this->req)('cashier', 'POST', '/sync/devices', ['branch_id' => $this->kandy->id])->assertForbidden();
    $d = ($this->device)();
    [, $events] = ($this->sale)(1, '1.00');
    ($this->push)($d, $events)->assertOk();
    $id = ($this->in)(fn () => SyncConflict::query()->value('id'));

    expect(($this->req)('kandy.manager', 'GET', '/sync/conflicts')->assertOk()->json('data'))->toBe([]);
    ($this->req)('kandy.manager', 'POST', "/sync/conflicts/{$id}/resolve", ['action' => 'void'])->assertForbidden();
    ($this->req)('cashier', 'GET', '/sync/conflicts')->assertForbidden();

    // An order.created naming another branch is refused.
    $c = (string) Str::uuid();
    expect(($this->push)($d, [($this->ev)('order.created', ['client_order_id' => $c, 'branch_id' => $this->kandy->id, 'order_type' => 'takeaway'])])->json('data.results.0'))
        ->toMatchArray(['status' => 'rejected', 'error_code' => 'branch_mismatch']);
});

it('validates the push envelope: at most 100 events, uuids, no repeated event ids', function () {
    $d = ($this->device)();
    $e = ($this->ev)('order.sent', ['client_order_id' => (string) Str::uuid()]);
    ($this->push)($d, array_fill(0, 101, $e))->assertStatus(422);
    ($this->push)($d, [$e, $e])->assertStatus(422);
    ($this->push)($d, [['event_uuid' => 'nope', 'event_type' => 'order.sent', 'payload' => []]])->assertStatus(422);
});

it('refuses a device registered by another user (device_not_owned)', function () {
    $d = ($this->device)('cashier');
    [, $events] = ($this->sale)();
    ($this->push)($d, $events, 'manager')->assertForbidden()->assertJsonPath('success', false);
    ($this->req)('manager', 'GET', '/sync/pull', ['device_id' => $d])->assertForbidden();
    expect(($this->in)(fn () => Order::query()->count()))->toBe(0);
});

it('rejects events whose user_id is missing or not the signed-in user (user_mismatch)', function () {
    $d = ($this->device)();
    [, $a] = ($this->sale)();
    [, $b] = ($this->sale)();
    $a[0]['user_id'] = ($this->uid)('manager');
    $b[0]['user_id'] = null;
    $res = ($this->push)($d, [$a[0], $b[0]])->assertOk()->json('data.results');
    expect(collect($res)->pluck('status')->all())->toBe(['rejected', 'rejected'])
        ->and(collect($res)->pluck('error_code')->all())->toBe(['user_mismatch', 'user_mismatch'])
        ->and(($this->in)(fn () => Order::query()->count()))->toBe(0);
});

it('rejects events more than 5 minutes ahead or older than 7 days (occurred_at_invalid)', function () {
    $d = ($this->device)();
    $make = function (string $at) {
        [, $e] = ($this->sale)();
        $e[0]['occurred_at'] = $at;

        return $e[0];
    };
    $res = ($this->push)($d, [
        $make(now()->addMinutes(6)->toIso8601String()), $make(now()->subDays(8)->toIso8601String()),
        $make(now()->addMinutes(4)->toIso8601String()), $make(now()->subDays(6)->toIso8601String()),
    ])->assertOk()->json('data.results');
    expect(collect($res)->pluck('error_code')->all())->toBe(['occurred_at_invalid', 'occurred_at_invalid', null, null])
        ->and(collect($res)->pluck('status')->all())->toBe(['rejected', 'rejected', 'accepted', 'accepted']);
});

it('throttles sync push to 30 a minute per user', function () {
    $d = ($this->device)();
    $e = fn () => ($this->ev)('order.sent', ['client_order_id' => (string) Str::uuid()]);
    for ($i = 0; $i < 30; $i++) {
        ($this->push)($d, [$e()])->assertOk();
    }
    ($this->push)($d, [$e()])->assertStatus(429);
});

it('syncs the M10 hold flag: a held offline order is not sent to the kitchen until resumed', function () {
    $d = ($this->device)();
    $c = (string) Str::uuid();
    $res = ($this->push)($d, [
        ($this->ev)('order.created', ['client_order_id' => $c, 'branch_id' => $this->main->id, 'order_type' => 'takeaway']),
        ($this->ev)('order.item_added', ['client_order_id' => $c, 'client_line_id' => (string) Str::uuid(), 'menu_item_id' => $this->ids['teaItem'], 'variant_id' => $this->ids['tea'], 'quantity' => 1, 'unit_price' => $this->teaPrice]),
        ($this->ev)('order.held', ['client_order_id' => $c, 'label' => 'Table by door']),
        ($this->ev)('order.sent', ['client_order_id' => $c]),
    ]);
    expect(($this->statuses)($res))->toBe(['accepted', 'accepted', 'accepted', 'rejected'])
        ->and($res->json('data.results.3.error_code'))->toBe('order_held')
        ->and(($this->in)(fn () => Order::query()->where('client_order_id', $c)->value('hold_label')))->toBe('Table by door');

    app('auth')->forgetGuards();
    expect(($this->statuses)(($this->push)($d, [($this->ev)('order.resumed', ['client_order_id' => $c]), ($this->ev)('order.sent', ['client_order_id' => $c])])))
        ->toBe(['accepted', 'accepted'])
        ->and(($this->in)(fn () => Order::query()->where('client_order_id', $c)->value('held_at')))->toBeNull();
});
