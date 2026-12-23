<?php

use App\Modules\Pos\Order;
use App\Modules\Users\User;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../M4/Setup.php';

/** M10c c2 QA gaps (docs/m10c-spec.md §c2 5–7): part payment void, offline payment on a split bill, undo version, part bounds, scope, audit. */
beforeEach(function () {
    m4Setup($this);
    $this->o = "/branches/{$this->main->id}/orders";
    $this->bills = "/branches/{$this->main->id}/bills";
    $this->split = fn (string $bill, int $version, array $body, string $who = 'cashier') => ($this->req)($who, 'POST', "{$this->bills}/{$bill}/split", ['version' => $version] + $body);
    $this->pay = fn (string $bill, int $version, ?string $split, string $amount) => ($this->req)('cashier', 'POST', "{$this->bills}/{$bill}/payments",
        ['version' => $version, 'split_id' => $split, 'payments' => [['method' => 'cash', 'amount' => $amount]]]);
    /** Takeaway kottu x1 + tea x2, billed; returns [bill, version, kottuLine, teaLine]. */
    $this->billed2 = function () {
        $o = ($this->req)('cashier', 'POST', $this->o, ['order_type' => 'takeaway', 'lines' => [($this->kottuLine)(1), ($this->teaLine)(2)]])->assertCreated()->json('data');
        $b = ($this->req)('cashier', 'POST', "{$this->o}/{$o['id']}/bill", ['version' => $o['version']])->assertCreated()->json('data');

        return [$b, $o['version'] + 1, ...array_column($b['lines'], 'id'), $o];
    };
    $this->two = fn (string $k, string $t) => ['mode' => 'item', 'parts' => [['lines' => [['bill_line_id' => $k, 'quantity' => 1]]], ['lines' => [['bill_line_id' => $t, 'quantity' => 2]]]]];
    $this->audits = fn (string $action) => ($this->in)(fn () => DB::connection('tenant')->table('audit_logs')->where('action', $action)->count());
});

it('voiding a part payment reopens that part and the order', function () {
    [$b, $v, $k, $t] = ($this->billed2)();
    $s = ($this->split)($b['id'], $v++, ($this->two)($k, $t))->assertCreated()->json('data');
    ($this->pay)($b['id'], $v++, $s['splits'][1]['id'], $s['splits'][1]['grand_total'])->assertCreated(); // part 2 paid
    ($this->pay)($b['id'], $v++, $s['splits'][0]['id'], '100.00')->assertCreated(); // part 1 part-paid, bill still open
    $payId = ($this->in)(fn () => DB::connection('tenant')->table('payments')->where('bill_split_id', $s['splits'][0]['id'])->value('id'));
    ($this->req)('manager', 'POST', "/branches/{$this->main->id}/payments/{$payId}/void", ['reason' => 'Wrong part'])->assertOk();

    $bill = ($this->req)('cashier', 'GET', "{$this->bills}/{$b['id']}")->assertOk()->json('data');
    $part = collect($bill['splits'])->firstWhere('id', $s['splits'][0]['id']);
    expect($part['status'])->not->toBe('paid')->and($part['balance_due'])->toBe($part['grand_total'])
        ->and(collect($bill['splits'])->firstWhere('id', $s['splits'][1]['id'])['status'])->toBe('paid')
        ->and(($this->pay)($b['id'], $v + 1, $part['id'], $part['grand_total'])->assertCreated()->json('data.order_status'))->toBe('paid');
});

it('sends an offline cash payment without a part on a split bill to the conflict queue', function () {
    $device = ($this->req)('cashier', 'POST', '/sync/devices', ['branch_id' => $this->main->id, 'name' => 'Till 1'])->assertCreated()->json('data.device_id');
    $uid = ($this->in)(fn () => User::query()->where('email', "cashier@{$this->tenant->slug}.test")->value('id'));
    $ev = fn (string $type, array $p) => ['event_uuid' => (string) Str::uuid(), 'event_type' => $type, 'occurred_at' => now()->toIso8601String(), 'user_id' => $uid, 'payload' => $p];
    $push = fn (array $events) => ($this->req)('cashier', 'POST', '/sync/push', ['device_id' => $device, 'events' => $events])->assertOk()->json('data.results');
    $c = (string) Str::uuid();
    $price = ($this->in)(fn () => DB::connection('tenant')->table('item_variants')->where('id', $this->ids['tea'])->value('base_price'));
    ($this->unlinkTaxes)($this->ids['teaItem']);
    $res = $push([$ev('order.created', ['client_order_id' => $c, 'branch_id' => $this->main->id, 'order_type' => 'takeaway']),
        $ev('order.item_added', ['client_order_id' => $c, 'client_line_id' => (string) Str::uuid(), 'menu_item_id' => $this->ids['teaItem'], 'variant_id' => $this->ids['tea'], 'quantity' => 2, 'unit_price' => $price])]);
    expect(array_column($res, 'status'))->toBe(['accepted', 'accepted']);

    $o = ($this->in)(fn () => Order::query()->where('client_order_id', $c)->firstOrFail());
    $b = ($this->req)('cashier', 'POST', "{$this->o}/{$o->id}/bill", ['version' => $o->version])->assertCreated()->json('data');
    $line = $b['lines'][0]['id'];
    ($this->split)($b['id'], $o->version + 1, ['mode' => 'item', 'parts' => [['lines' => [['bill_line_id' => $line, 'quantity' => 1]]], ['lines' => [['bill_line_id' => $line, 'quantity' => 1]]]]])->assertCreated();

    $r = $push([$ev('payment.cash', ['client_order_id' => $c, 'amount' => $b['grand_total'], 'tendered' => $b['grand_total'], 'grand_total' => $b['grand_total']])])[0];
    expect($r['status'])->toBe('conflict')
        ->and(($this->in)(fn () => DB::connection('tenant')->table('payments')->count()))->toBe(0)
        ->and(($this->in)(fn () => DB::connection('tenant')->table('offline_sync_conflicts')->count()))->toBe(1);
});

it('refuses an undo with a stale version and audits split and unsplit', function () {
    [$b, $v, $k, $t] = ($this->billed2)();
    ($this->split)($b['id'], $v++, ($this->two)($k, $t))->assertCreated();
    expect(($this->audits)('bill_split'))->toBeGreaterThanOrEqual(1);
    ($this->req)('cashier', 'DELETE', "{$this->bills}/{$b['id']}/split", ['version' => $v - 1])->assertStatus(409);
    ($this->req)('cashier', 'DELETE', "{$this->bills}/{$b['id']}/split", ['version' => $v])->assertOk();
    expect(($this->audits)('bill_unsplit'))->toBeGreaterThanOrEqual(1);
});

it('allows 2 to 20 parts only', function () {
    $o = ($this->req)('cashier', 'POST', $this->o, ['order_type' => 'takeaway', 'lines' => [($this->teaLine)(21)]])->assertCreated()->json('data');
    $b = ($this->req)('cashier', 'POST', "{$this->o}/{$o['id']}/bill", ['version' => $o['version']])->assertCreated()->json('data');
    $line = $b['lines'][0]['id'];
    $parts = fn (int $n) => ['mode' => 'item', 'parts' => array_map(fn ($i) => ['lines' => [['bill_line_id' => $line, 'quantity' => $i === $n - 1 ? 21 - ($n - 1) : 1]]], range(0, $n - 1))];
    ($this->split)($b['id'], $o['version'] + 1, $parts(21))->assertStatus(422);
    ($this->split)($b['id'], $o['version'] + 1, $parts(20))->assertCreated()->assertJsonCount(20, 'data.splits');
    $s = ($this->req)('cashier', 'GET', "{$this->bills}/{$b['id']}")->json('data');
    expect((string) array_reduce($s['splits'], fn ($c, $p) => $c->plus($p['grand_total']), BigDecimal::zero())->toScale(2))->toBe($b['grand_total']);
});

it('keeps split and undo inside the branch and the orders.manage permission', function () {
    [$b, $v, $k, $t] = ($this->billed2)();
    $kandy = "/branches/{$this->kandy->id}/bills/{$b['id']}/split";
    ($this->req)('kandy.manager', 'POST', $kandy, ['version' => $v] + ($this->two)($k, $t))->assertNotFound();
    ($this->req)('kandy.manager', 'POST', "{$this->bills}/{$b['id']}/split", ['version' => $v] + ($this->two)($k, $t))->assertForbidden();
    ($this->req)('kandy.manager', 'DELETE', "{$this->bills}/{$b['id']}/split", ['version' => $v])->assertForbidden();
    expect(($this->in)(fn () => DB::connection('tenant')->table('bill_splits')->count()))->toBe(0);
});
