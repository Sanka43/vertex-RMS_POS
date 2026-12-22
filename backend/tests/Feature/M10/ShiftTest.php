<?php

use App\Modules\Menu\ItemVariant;
use App\Modules\Pos\Payment;
use App\Modules\Pos\Shift;
use App\Modules\Users\User;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../M4/Setup.php';

/** M10a shifts and cash-up (docs/m10-spec.md §1). Starts with no open shifts; tea has no taxes here. */
beforeEach(function () {
    m4Setup($this, openShifts: false);
    ($this->unlinkTaxes)($this->ids['teaItem']);
    $this->b = "/branches/{$this->main->id}";
    $this->drawer = fn (string $name = 'Till 1') => ($this->req)('manager', 'POST', "{$this->b}/cash-drawers", ['name' => $name])->assertCreated()->json('data.id');
    $this->open = fn (string $who, string $drawer, string $float = '1000.00') => ($this->req)($who, 'POST', "{$this->b}/shifts", ['cash_drawer_id' => $drawer, 'opening_float' => $float]);
    /** A billed tea order for MAIN: [order, bill]. */
    $this->teaBill = fn (int $qty = 2, string $who = 'cashier') => ($this->billed)(['order_type' => 'takeaway', 'lines' => [($this->teaLine)($qty)]], $who);
    $this->pay = fn (array $o, array $bill, string $method, string $who = 'cashier') => ($this->req)($who, 'POST', "{$this->b}/bills/{$bill['id']}/payments", ['version' => $o['version'] + 1,
        'payments' => [['method' => $method, 'amount' => $bill['balance_due']] + ($method === 'card' ? ['reference' => '1234'] : [])]], ['Idempotency-Key' => ($this->uuid)()]);
    $this->audits = fn (string $action) => ($this->in)(fn () => DB::connection('tenant')->table('audit_logs')->where('action', $action)->count());
});

it('refuses cash without an open shift but takes card, then takes cash once a shift is open', function () {
    [$o, $bill] = ($this->teaBill)();
    ($this->pay)($o, $bill, 'cash')->assertStatus(422)->assertJsonPath('error.code', 'shift_required');
    ($this->pay)($o, $bill, 'card')->assertCreated();

    expect(($this->req)('cashier', 'GET', "{$this->b}/shifts/current")->assertOk()->json('data'))->toBeNull();
    $shift = ($this->open)('cashier', ($this->drawer)())->assertCreated()->json('data');
    [$o2, $bill2] = ($this->teaBill)();
    $pay = ($this->pay)($o2, $bill2, 'cash')->assertCreated()->json('data.payments.0');
    expect(($this->in)(fn () => Payment::query()->find($pay['id'])->shift_id))->toBe($shift['id'])
        ->and(($this->audits)('shift_opened'))->toBe(1);
});

it('allows one open shift per drawer and per user (409)', function () {
    [$d1, $d2] = [($this->drawer)('Till 1'), ($this->drawer)('Till 2')];
    ($this->open)('cashier', $d1)->assertCreated();
    ($this->open)('manager', $d1)->assertStatus(409)->assertJsonPath('error.code', 'shift_already_open');
    ($this->open)('cashier', $d2)->assertStatus(409)->assertJsonPath('error.code', 'shift_already_open');
    ($this->open)('manager', $d2)->assertCreated();
    expect(($this->req)('manager', 'GET', "{$this->b}/cash-drawers")->json('data.*.in_use'))->toBe([true, true]);
});

it('computes expected cash to the cent: float + cash sales - cash refunds + in - out', function () {
    $shift = ($this->open)('manager', ($this->drawer)(), '1500.25')->assertCreated()->json('data.id');
    [$o1, $b1] = ($this->teaBill)(2, 'manager');
    [$o2, $b2] = ($this->teaBill)(3, 'manager');
    [$o3, $b3] = ($this->teaBill)(1, 'manager');
    ($this->pay)($o1, $b1, 'cash', 'manager')->assertCreated();
    ($this->pay)($o2, $b2, 'cash', 'manager')->assertCreated();
    ($this->pay)($o3, $b3, 'card', 'manager')->assertCreated(); // card: not in the drawer
    ($this->req)('manager', 'POST', "{$this->b}/orders/{$o1['id']}/refunds", ['reason' => 'Cold tea', 'method' => 'cash', 'amount' => '10.10'], ['Idempotency-Key' => ($this->uuid)()])->assertCreated();
    ($this->req)('manager', 'POST', "{$this->b}/shifts/{$shift}/movements", ['type' => 'in', 'amount' => '200.05', 'reason' => 'Change top-up'])->assertCreated();
    ($this->req)('manager', 'POST', "{$this->b}/shifts/{$shift}/movements", ['type' => 'out', 'amount' => '75.50', 'reason' => 'Gas cylinder'])->assertCreated();

    $expected = (string) BigDecimal::of('1500.25')->plus($b1['grand_total'])->plus($b2['grand_total'])->minus('10.10')->plus('200.05')->minus('75.50');
    expect(($this->req)('manager', 'GET', "{$this->b}/shifts/current")->json('data.totals.expected'))->toBe($expected);

    $r = ($this->req)('manager', 'POST', "{$this->b}/shifts/{$shift}/close", ['counted_cash' => $expected])->assertOk()->json('data');
    expect($r['status'])->toBe('closed')->and($r['expected_cash'])->toBe($expected)->and($r['variance'])->toBe('0.00')->and($r['approved_by'])->toBeNull()
        ->and(collect($r['payments_by_method'])->pluck('count', 'method')->all())->toEqual(['card' => 1, 'cash' => 2])
        ->and($r['refunds_by_method'][0])->toMatchArray(['method' => 'cash', 'total' => '10.10'])
        ->and($r['movements'])->toHaveCount(2)
        ->and(($this->audits)('shift_closed'))->toBe(1);

    // Closed is final: no more movements, no second close.
    ($this->req)('manager', 'POST', "{$this->b}/shifts/{$shift}/movements", ['type' => 'in', 'amount' => '1', 'reason' => 'Late'])->assertStatus(409);
    ($this->req)('manager', 'POST', "{$this->b}/shifts/{$shift}/close", ['counted_cash' => '0'])->assertStatus(409)->assertJsonPath('error.code', 'shift_closed');
});

it('refuses a cash refund without an open shift', function () {
    ($this->open)('cashier', ($this->drawer)())->assertCreated();
    [$o, $bill] = ($this->teaBill)();
    ($this->pay)($o, $bill, 'cash')->assertCreated();
    ($this->req)('manager', 'POST', "{$this->b}/orders/{$o['id']}/refunds", ['reason' => 'Wrong order', 'method' => 'cash', 'amount' => '5.00'], ['Idempotency-Key' => ($this->uuid)()])
        ->assertStatus(422)->assertJsonPath('error.code', 'shift_required');
});

it('needs a manager and a reason for a variance above the branch threshold, and audits the approval', function () {
    $shift = ($this->open)('cashier', ($this->drawer)(), '1000.00')->assertCreated()->json('data.id');
    ($this->req)('cashier', 'POST', "{$this->b}/shifts/{$shift}/close", ['counted_cash' => '400.00', 'variance_reason' => 'Short'])
        ->assertStatus(422)->assertJsonPath('error.code', 'variance_approval_required');
    ($this->req)('manager', 'POST', "{$this->b}/shifts/{$shift}/close", ['counted_cash' => '400.00'])
        ->assertStatus(422)->assertJsonPath('error.code', 'variance_reason_required');
    $r = ($this->req)('manager', 'POST', "{$this->b}/shifts/{$shift}/close", ['counted_cash' => '400.00', 'variance_reason' => 'Note found missing'])->assertOk()->json('data');
    expect($r['variance'])->toBe('-600.00')->and($r['approved_by']['name'])->toBe('Kamal Perera')->and($r['closed_by']['name'])->toBe('Kamal Perera')
        ->and(($this->audits)('shift_variance_approved'))->toBe(1);

    // Within the (editable) threshold a cashier closes alone.
    ($this->req)('manager', 'PATCH', $this->b, ['cash_variance_threshold' => '50.00'])->assertOk();
    $s2 = ($this->open)('cashier', ($this->drawer)('Till 2'), '100.00')->assertCreated()->json('data.id');
    expect(($this->req)('cashier', 'POST', "{$this->b}/shifts/{$s2}/close", ['counted_cash' => '60.00'])->assertOk()->json('data.variance'))->toBe('-40.00');
});

it('records an offline cash payment synced after close as a post-close adjustment of the shift open then', function () {
    $shift = ($this->open)('cashier', ($this->drawer)(), '0.00')->assertCreated()->json('data.id');
    $device = ($this->req)('cashier', 'POST', '/sync/devices', ['branch_id' => $this->main->id, 'name' => 'Till 1'])->assertCreated()->json('data.device_id');
    $price = ($this->in)(fn () => ItemVariant::query()->whereKey($this->ids['tea'])->value('base_price'));
    $this->travel(5)->minutes();
    $at = now()->subMinutes(2)->toIso8601String(); // while the shift was still open on the device
    ($this->req)('cashier', 'POST', "{$this->b}/shifts/{$shift}/close", ['counted_cash' => '0.00'])->assertOk();

    $this->travel(1)->seconds(); // timestamps are stored to the second
    $c = (string) Str::uuid();
    $uid = ($this->in)(fn () => User::query()->where('email', "cashier@{$this->tenant->slug}.test")->value('id'));
    $ev = fn (string $type, array $p) => ['event_uuid' => (string) Str::uuid(), 'event_type' => $type, 'occurred_at' => $at, 'user_id' => $uid, 'payload' => $p];
    ($this->req)('cashier', 'POST', '/sync/push', ['device_id' => $device, 'events' => [
        $ev('order.created', ['client_order_id' => $c, 'branch_id' => $this->main->id, 'order_type' => 'takeaway', 'tax_total' => '0.00', 'grand_total' => $price]),
        $ev('order.item_added', ['client_order_id' => $c, 'client_line_id' => (string) Str::uuid(), 'menu_item_id' => $this->ids['teaItem'], 'variant_id' => $this->ids['tea'], 'quantity' => 1, 'unit_price' => $price]),
        $ev('payment.cash', ['client_order_id' => $c, 'amount' => $price, 'tendered' => $price, 'tax_total' => '0.00', 'grand_total' => $price, 'shift_id' => (string) Str::uuid()]),
    ]])->assertOk();

    $r = ($this->req)('cashier', 'GET', "{$this->b}/shifts/{$shift}/report")->assertOk()->json('data');
    expect($r['post_close_adjustments'])->toHaveCount(1)
        ->and($r['post_close_adjustments'][0])->toMatchArray(['amount' => $price, 'is_offline' => true])
        ->and($r['totals']['post_close'])->toBe($price)
        ->and($r['expected_cash'])->toBe('0.00'); // stored expected cash never changes after close
});

it('hides another cashier\'s shift from a cashier but shows every shift to a manager', function () {
    $mine = ($this->open)('manager', ($this->drawer)('Till 1'))->assertCreated()->json('data.id');
    $theirs = ($this->open)('cashier', ($this->drawer)('Till 2'))->assertCreated()->json('data.id');
    ($this->req)('cashier', 'GET', "{$this->b}/shifts/{$mine}/report")->assertNotFound();
    ($this->req)('cashier', 'POST', "{$this->b}/shifts/{$mine}/movements", ['type' => 'in', 'amount' => '1', 'reason' => 'Nope'])->assertNotFound();
    expect(($this->req)('cashier', 'GET', "{$this->b}/shifts")->json('data.*.id'))->toBe([$theirs])
        ->and(($this->req)('manager', 'GET', "{$this->b}/shifts")->json('data'))->toHaveCount(2);
    ($this->req)('manager', 'GET', "{$this->b}/shifts/{$theirs}/report")->assertOk();
    // Kitchen has no pos.shift; a cashier cannot add drawers.
    ($this->req)('kitchen', 'GET', "{$this->b}/shifts")->assertForbidden();
    ($this->req)('cashier', 'POST', "{$this->b}/cash-drawers", ['name' => 'X'])->assertForbidden();
    expect(($this->in)(fn () => Shift::query()->count()))->toBe(2);
});

it('lets only the owner move cash; a manager on another cashier\'s shift is an audited override', function () {
    $theirs = ($this->open)('cashier', ($this->drawer)())->assertCreated()->json('data.id');
    ($this->req)('cashier', 'POST', "{$this->b}/shifts/{$theirs}/movements", ['type' => 'in', 'amount' => '10.00', 'reason' => 'Own top-up'])->assertCreated();
    expect(($this->audits)('shift_movement_override'))->toBe(0);
    ($this->req)('manager', 'POST', "{$this->b}/shifts/{$theirs}/movements", ['type' => 'out', 'amount' => '5.00', 'reason' => 'Petty cash'])->assertCreated();
    $row = ($this->in)(fn () => DB::connection('tenant')->table('audit_logs')->where('action', 'shift_movement_override')->first());
    expect($row)->not->toBeNull()->and(json_decode($row->new_values, true))->toMatchArray(['amount' => '5.00', 'type' => 'out', 'shift_owner' => ($this->in)(fn () => Shift::query()->whereKey($theirs)->value('user_id'))]);
});

it('names the effective 500.00 default limit in the variance error', function () {
    ($this->req)('manager', 'PATCH', $this->b, ['cash_variance_threshold' => null]);
    $shift = ($this->open)('cashier', ($this->drawer)())->assertCreated()->json('data.id');
    $res = ($this->req)('cashier', 'POST', "{$this->b}/shifts/{$shift}/close", ['counted_cash' => '0.00'])->assertStatus(422);
    expect($res->json('message'))->toContain('limit of 500.00');
});

it('flags offline cash that is stale or has no open shift as a sync conflict, and rejects a stale offline hold', function () {
    $device = ($this->req)('cashier', 'POST', '/sync/devices', ['branch_id' => $this->main->id, 'name' => 'Till 1'])->assertCreated()->json('data.device_id');
    $price = ($this->in)(fn () => ItemVariant::query()->whereKey($this->ids['tea'])->value('base_price'));
    $uid = ($this->in)(fn () => User::query()->where('email', "cashier@{$this->tenant->slug}.test")->value('id'));
    $push = function (array $events) use ($device) {
        app('auth')->forgetGuards();

        return ($this->req)('cashier', 'POST', '/sync/push', ['device_id' => $device, 'events' => $events])->assertOk()->json('data.results');
    };
    $sale = function (string $at, string $payAt, bool $hold = false) use ($price, $uid) {
        $c = (string) Str::uuid();
        $ev = fn (string $type, array $p, string $t) => ['event_uuid' => (string) Str::uuid(), 'event_type' => $type, 'occurred_at' => $t, 'user_id' => $uid, 'payload' => $p];

        return [
            $ev('order.created', ['client_order_id' => $c, 'branch_id' => $this->main->id, 'order_type' => 'takeaway', 'tax_total' => '0.00', 'grand_total' => $price], $at),
            $ev('order.item_added', ['client_order_id' => $c, 'client_line_id' => (string) Str::uuid(), 'menu_item_id' => $this->ids['teaItem'], 'variant_id' => $this->ids['tea'], 'quantity' => 1, 'unit_price' => $price], $at),
            $hold ? $ev('order.held', ['client_order_id' => $c], $payAt)
                : $ev('payment.cash', ['client_order_id' => $c, 'amount' => $price, 'tendered' => $price, 'tax_total' => '0.00', 'grand_total' => $price], $payAt),
        ];
    };

    // 1) No shift open at that time (and none now): recorded, but flagged, not silently shiftless.
    $r = $push($sale(now()->toIso8601String(), now()->toIso8601String()));
    expect($r[2]['status'])->toBe('conflict')->and($r[2]['conflict']['conflict_type'])->toBe('offline_cash_no_shift');

    // 2) Older than 24h: goes to the current open shift and is flagged.
    $shift = ($this->open)('cashier', ($this->drawer)())->assertCreated()->json('data.id');
    $old = now()->subHours(30)->toIso8601String();
    $r = $push($sale(now()->toIso8601String(), $old));
    expect($r[2]['status'])->toBe('conflict')->and($r[2]['conflict']['conflict_type'])->toBe('occurred_at_stale')
        ->and(($this->in)(fn () => Payment::query()->whereKey($r[2]['server_id'] ?? $r[2]['conflict']['server_version']['payment_id'])->value('shift_id')))->toBe($shift);

    // 3) Before the device's last sync (the pushes above set it): stale too.
    $this->travel(10)->minutes();
    $r = $push($sale(now()->toIso8601String(), now()->subMinutes(20)->toIso8601String()));
    expect($r[2]['conflict']['conflict_type'])->toBe('occurred_at_stale');

    // 4) A fresh payment inside the open shift is accepted normally.
    $r = $push($sale(now()->toIso8601String(), now()->toIso8601String()));
    expect($r[2]['status'])->toBe('accepted');

    // 5) A stale offline hold is rejected.
    $r = $push($sale(now()->toIso8601String(), now()->subMinutes(20)->toIso8601String(), true));
    expect($r[2]['status'])->toBe('rejected')->and($r[2]['error_code'])->toBe('occurred_at_stale');
});
