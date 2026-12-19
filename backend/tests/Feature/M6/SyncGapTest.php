<?php

use App\Modules\Menu\ItemVariant;
use App\Modules\Pos\Bill;
use App\Modules\Pos\Order;
use App\Modules\Pos\OrderLine;
use App\Modules\Pos\Payment;
use App\Modules\Sync\SyncConflict;
use App\Modules\Users\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../M4/Setup.php';

/** M6 QA gaps (docs/m6-spec.md): conflict void, accept after online settle, offline void/send, two devices, revoke rights. */
beforeEach(function () {
    m4Setup($this);
    ($this->unlinkTaxes)($this->ids['teaItem']);
    $this->teaPrice = ($this->in)(fn () => ItemVariant::query()->whereKey($this->ids['tea'])->value('base_price'));
    $this->device = fn (string $who = 'cashier', string $name = 'Till 1') => ($this->req)($who, 'POST', '/sync/devices', ['branch_id' => $this->main->id, 'name' => $name])
        ->assertCreated()->json('data.device_id');
    $this->ev = fn (string $type, array $payload) => ['event_uuid' => (string) Str::uuid(), 'event_type' => $type, 'occurred_at' => now()->toIso8601String(), 'payload' => $payload];
    $this->created = fn (string $c, array $extra = []) => ($this->ev)('order.created', $extra + ['client_order_id' => $c, 'branch_id' => $this->main->id, 'order_type' => 'takeaway']);
    $this->added = fn (string $c, string $line, int $qty = 1, ?string $unit = null) => ($this->ev)('order.item_added', ['client_order_id' => $c, 'client_line_id' => $line,
        'menu_item_id' => $this->ids['teaItem'], 'variant_id' => $this->ids['tea'], 'quantity' => $qty, 'unit_price' => $unit ?? $this->teaPrice]);
    $this->cash = fn (string $c, string $amount) => ($this->ev)('payment.cash', ['client_order_id' => $c, 'amount' => $amount, 'tendered' => '5000.00', 'grand_total' => $amount]);
    $this->uid = fn (string $who) => ($this->in)(fn () => User::query()->where('email', "{$who}@{$this->tenant->slug}.test")->value('id'));
    /** Events carry the signed-in user's id unless a test sets one. */
    $this->push = fn (string $device, array $events, string $who = 'cashier') => ($this->req)($who, 'POST', '/sync/push', ['device_id' => $device,
        'events' => array_map(fn ($e) => $e + ['user_id' => ($this->uid)($who)], $events)]);
    $this->money = fn ($v) => number_format((float) $v, 2, '.', '');
    /** Push a sale whose cash total disagrees with the server, so the cash is held behind a total_mismatch conflict. */
    $this->heldSale = function (string $device) {
        $c = (string) Str::uuid();
        $res = ($this->push)($device, [($this->created)($c), ($this->added)($c, (string) Str::uuid(), 2), ($this->cash)($c, '1.00')])->assertOk()->json('data.results');
        expect($res[2]['conflict']['conflict_type'])->toBe('total_mismatch');

        return [$c, $res[2]['conflict']['id']];
    };
});

it('lets a manager void a held cash conflict: no payment, order stays billed, audited, and it cannot be resolved twice', function () {
    $d = ($this->device)();
    [$c, $id] = ($this->heldSale)($d);

    ($this->req)('manager', 'POST', "/sync/conflicts/{$id}/resolve", ['action' => 'void'])->assertOk()
        ->assertJsonPath('data.resolution_status', 'voided')->assertJsonPath('data.resolved_by', fn ($v) => is_string($v));
    ($this->req)('manager', 'POST', "/sync/conflicts/{$id}/resolve", ['action' => 'accept'])->assertStatus(409);
    ($this->req)('manager', 'POST', "/sync/conflicts/{$id}/resolve", ['action' => 'nope'])->assertStatus(422);

    expect(($this->in)(fn () => Payment::query()->count()))->toBe(0)
        ->and(($this->in)(fn () => Order::query()->where('client_order_id', $c)->value('status')))->toBe('billed')
        ->and(($this->in)(fn () => DB::connection('tenant')->table('audit_logs')->where('action', 'conflict_resolved')->count()))->toBe(1);
    expect(collect(($this->req)('manager', 'GET', '/sync/conflicts', ['status' => 'voided'])->assertOk()->json('data'))->pluck('id')->all())->toBe([$id])
        ->and(($this->req)('manager', 'GET', '/sync/conflicts', ['status' => 'open'])->json('data'))->toBe([]);
});

it('blocks later events while a version conflict is open, and applies them once a manager voids it', function () {
    $d = ($this->device)();
    $c = (string) Str::uuid();
    ($this->push)($d, [($this->created)($c)])->assertOk();
    $order = ($this->in)(fn () => Order::query()->where('client_order_id', $c)->first());
    ($this->req)('cashier', 'PATCH', "/branches/{$this->main->id}/orders/{$order->id}", ['version' => $order->version, 'note' => 'edited online'])->assertOk();

    $res = ($this->push)($d, [($this->added)($c, (string) Str::uuid())])->json('data.results.0');
    expect($res['status'])->toBe('conflict');
    expect(($this->push)($d, [($this->added)($c, (string) Str::uuid())])->json('data.results.0.error_code'))->toBe('dependency_failed');
    ($this->req)('manager', 'POST', "/sync/conflicts/{$res['conflict']['id']}/resolve", ['action' => 'void'])->assertOk()->assertJsonPath('data.resolution_status', 'voided');

    expect(($this->push)($d, [($this->added)($c, (string) Str::uuid())])->json('data.results.0.status'))->toBe('accepted')
        ->and(($this->in)(fn () => OrderLine::query()->where('order_id', $order->id)->count()))->toBe(1);
});

it('refuses to accept a held cash conflict once the bill was settled online, and leaves it open', function () {
    $d = ($this->device)();
    [$c, $id] = ($this->heldSale)($d);
    [$order, $bill] = ($this->in)(fn () => [$o = Order::query()->where('client_order_id', $c)->first(), Bill::query()->where('order_id', $o->id)->first()]);
    ($this->req)('cashier', 'POST', "/branches/{$this->main->id}/bills/{$bill->id}/payments",
        ['version' => $order->version, 'payments' => [['method' => 'cash', 'amount' => $bill->balance_due]]], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();

    ($this->req)('manager', 'POST', "/sync/conflicts/{$id}/resolve", ['action' => 'accept'])->assertStatus(422)->assertJsonPath('error_code', fn ($v) => $v === null || $v === 'bill_not_payable');
    expect(($this->in)(fn () => SyncConflict::query()->whereKey($id)->value('resolution_status')))->toBe('open')
        ->and(($this->in)(fn () => Payment::query()->count()))->toBe(1);
});

it('voids an offline line and sends the order to the kitchen through sync', function () {
    $d = ($this->device)();
    $c = (string) Str::uuid();
    [$keep, $drop] = [(string) Str::uuid(), (string) Str::uuid()];
    $res = ($this->push)($d, [
        ($this->created)($c), ($this->added)($c, $keep, 1), ($this->added)($c, $drop, 3),
        ($this->ev)('order.item_voided', ['client_order_id' => $c, 'client_line_id' => $drop, 'reason' => 'Customer changed mind']),
        ($this->ev)('order.sent', ['client_order_id' => $c]),
        ($this->cash)($c, ($this->money)($this->teaPrice)),
    ])->assertOk()->json('data.results');

    expect(collect($res)->pluck('status')->all())->toBe(['accepted', 'accepted', 'accepted', 'accepted', 'accepted', 'accepted']);
    $lines = ($this->in)(fn () => OrderLine::query()->whereIn('order_id', Order::query()->where('client_order_id', $c)->select('id'))->get());
    expect($lines->whereNotNull('voided_at')->count())->toBe(1)
        ->and($lines->firstWhere('id', $res[3]['server_id'])->void_reason)->toBe('Customer changed mind')
        ->and(($this->in)(fn () => Order::query()->where('client_order_id', $c)->value('status')))->toBe('paid');
});

it('records the cash of a sale after a repeated offline void (only the duplicate void is refused)', function () {
    $d = ($this->device)();
    $c = (string) Str::uuid();
    [$keep, $drop] = [(string) Str::uuid(), (string) Str::uuid()];
    $void = fn () => ($this->ev)('order.item_voided', ['client_order_id' => $c, 'client_line_id' => $drop, 'reason' => 'double tap']);
    $res = ($this->push)($d, [($this->created)($c), ($this->added)($c, $keep), ($this->added)($c, $drop), $void(), $void(),
        ($this->cash)($c, ($this->money)($this->teaPrice))])->json('data.results');

    expect(collect($res)->pluck('error_code')->all())->toBe([null, null, null, null, 'line_already_voided', null])
        ->and(($this->in)(fn () => Payment::query()->count()))->toBe(1)
        ->and(($this->in)(fn () => Order::query()->where('client_order_id', $c)->value('status')))->toBe('paid')
        ->and(($this->in)(fn () => SyncConflict::query()->count()))->toBe(0)
        ->and(($this->req)('manager', 'GET', '/sync/conflicts')->json('data'))->toBe([]);
});

it('lets a manager void a price_changed conflict: the line stays at the server price and nothing else changes', function () {
    $d = ($this->device)();
    $c = (string) Str::uuid();
    $res = ($this->push)($d, [($this->created)($c), ($this->added)($c, (string) Str::uuid(), 2, '1.00')])->json('data.results.1');
    expect($res['conflict']['conflict_type'])->toBe('price_changed');
    $id = $res['conflict']['id'];
    $audits = ($this->auditCount)();

    ($this->req)('cashier', 'POST', "/sync/conflicts/{$id}/resolve", ['action' => 'void'])->assertForbidden();
    ($this->req)('manager', 'POST', "/sync/conflicts/{$id}/resolve", ['action' => 'void'])->assertOk()->assertJsonPath('data.resolution_status', 'voided');
    ($this->req)('manager', 'POST', "/sync/conflicts/{$id}/resolve", ['action' => 'void'])->assertStatus(409);

    $line = ($this->in)(fn () => OrderLine::query()->whereKey($res['server_id'])->first());
    expect($line->unit_price)->toBe($this->teaPrice)->and($line->voided_at)->toBeNull()
        ->and(($this->in)(fn () => Payment::query()->count()))->toBe(0)
        ->and(($this->auditCount)() - $audits)->toBe(1);
});

it('refuses a void of an unknown line but still applies later independent events', function () {
    $d = ($this->device)();
    $c = (string) Str::uuid();
    $line = (string) Str::uuid();
    $res = ($this->push)($d, [($this->created)($c), ($this->ev)('order.item_voided', ['client_order_id' => $c, 'client_line_id' => $line, 'reason' => 'oops']), ($this->added)($c, $line)])->json('data.results');
    expect(collect($res)->pluck('error_code')->all())->toBe([null, 'dependency_failed', null]);
});

it('refuses every later event of an order whose order.created was rejected', function () {
    $d = ($this->device)();
    $c = (string) Str::uuid();
    $res = ($this->push)($d, [($this->created)($c, ['order_type' => 'dine_in']), ($this->added)($c, (string) Str::uuid()), ($this->cash)($c, '10.00')])->json('data.results');
    expect(collect($res)->pluck('status')->all())->toBe(['rejected', 'rejected', 'rejected'])
        ->and(collect($res)->pluck('error_code')->slice(1)->values()->all())->toBe(['dependency_failed', 'dependency_failed'])
        ->and(($this->in)(fn () => Payment::query()->count()))->toBe(0);
});

it('keeps two devices on one branch apart: same event id from another device is refused, same client order id cannot be created twice', function () {
    [$a, $b] = [($this->device)('cashier', 'Till A'), ($this->device)('manager', 'Till B')];
    $c = (string) Str::uuid();
    $create = ($this->created)($c);
    expect(($this->push)($a, [$create])->json('data.results.0.status'))->toBe('accepted')
        ->and(($this->push)($b, [$create], 'manager')->json('data.results.0'))->toMatchArray(['status' => 'rejected', 'error_code' => 'idempotency_mismatch'])
        ->and(($this->push)($b, [($this->created)($c)], 'manager')->json('data.results.0'))->toMatchArray(['status' => 'rejected', 'error_code' => 'order_already_synced']);

    // Interleaved sales from both tills all land.
    [$ca, $cb] = [(string) Str::uuid(), (string) Str::uuid()];
    $p = ($this->money)($this->teaPrice);
    ($this->push)($a, [($this->created)($ca), ($this->added)($ca, (string) Str::uuid())])->assertOk();
    ($this->push)($b, [($this->created)($cb), ($this->added)($cb, (string) Str::uuid()), ($this->cash)($cb, $p)], 'manager')->assertOk();
    ($this->push)($a, [($this->cash)($ca, $p)])->assertOk();
    expect(($this->in)(fn () => Order::query()->whereIn('client_order_id', [$ca, $cb])->pluck('status')->unique()->all()))->toBe(['paid'])
        ->and(($this->in)(fn () => Payment::query()->pluck('device_id')->sort()->values()->all()))->toBe(collect([$a, $b])->sort()->values()->all());
});

it('lets only the device owner or a branch manager revoke a device', function () {
    $d = ($this->device)('manager', 'Manager till');
    ($this->req)('cashier', 'DELETE', "/sync/devices/{$d}")->assertForbidden();
    ($this->req)('kandy.manager', 'DELETE', "/sync/devices/{$d}")->assertForbidden();
    $mine = ($this->device)();
    ($this->req)('manager', 'DELETE', "/sync/devices/{$mine}")->assertOk()->assertJsonPath('data.status', 'revoked');
    ($this->push)($mine, [($this->created)((string) Str::uuid())])->assertForbidden();
});

it('rejects unknown event types and an invalid dine-in order without a table', function () {
    $d = ($this->device)();
    $res = ($this->push)($d, [
        ($this->ev)('order.discounted', ['client_order_id' => (string) Str::uuid()]),
        ($this->created)((string) Str::uuid(), ['order_type' => 'dine_in']),
        ($this->created)((string) Str::uuid(), ['order_type' => 'dine_in', 'table_id' => $this->ids['K1']]),
    ])->assertOk()->json('data.results');
    expect(collect($res)->pluck('error_code')->all())->toMatchArray([0 => 'unsupported_event', 1 => 'validation_failed'])
        ->and($res[2]['status'])->toBe('rejected');
});

it('refuses an unknown device id with 403 and an offline push from a kandy manager to a main device', function () {
    ($this->push)((string) Str::uuid(), [($this->created)((string) Str::uuid())])->assertForbidden();
    $d = ($this->device)();
    ($this->push)($d, [($this->created)((string) Str::uuid())], 'kandy.manager')->assertForbidden();
});
