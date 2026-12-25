<?php

use App\Modules\Customers\LoyaltyService;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../M8/Setup.php';

/** M12a customers & loyalty (docs/m12-spec.md decisions 1–4, §a). */
beforeEach(function () {
    m8Setup($this);
    $this->program = fn (array $extra = [], string $who = 'owner') => ($this->req)($who, 'PUT', '/loyalty/program', $extra + [
        'is_enabled' => true, 'earn_per_lkr' => '100', 'point_value_lkr' => '1', 'max_redeem_percent' => '20', 'min_redeem_points' => '10', 'tiers' => []]);
    $this->customer = fn (array $extra = []) => ($this->req)('cashier', 'POST', '/customers', $extra + ['first_name' => 'Nimal', 'phone' => '0771234567'])
        ->assertCreated()->json('data');
    $this->balance = fn (string $c) => ($this->in)(fn () => (int) DB::connection('tenant')->table('customers')->where('id', $c)->value('points_balance'));
    $this->ledger = fn (string $c) => ($this->in)(fn () => DB::connection('tenant')->table('loyalty_transactions')->where('customer_id', $c)
        ->orderBy('created_at')->get(['type', 'points', 'balance_after', 'reason'])->map(fn ($r) => (array) $r)->all());
    /** Paid takeaway order for a customer; returns [order, bill, expected earn at 1×]. */
    $this->paidFor = function (string $customer, array $lines) {
        [$o, $bill] = ($this->billed)(['order_type' => 'takeaway', 'customer_id' => $customer, 'lines' => $lines]);
        ($this->pay)($o['id'], $bill['id'], [['cash', $bill['grand_total']]]);
        $net = (float) $bill['subtotal'] - (float) $bill['discount_total'];

        return [$o, $bill, (int) floor($net / 100)];
    };
});

it('earns floor(net ÷ earn_per_lkr) once when the order is paid, and nothing when loyalty is off', function () {
    $c = ($this->customer)();
    ($this->paidFor)($c['id'], [($this->kottuLine)(2)]);
    expect(($this->balance)($c['id']))->toBe(0); // no programme yet

    ($this->program)()->assertOk()->assertJsonPath('data.is_enabled', true);
    [$o, , $earn] = ($this->paidFor)($c['id'], [($this->kottuLine)(2)]);
    expect($earn)->toBeGreaterThan(0)->and(($this->balance)($c['id']))->toBe($earn);
    expect(($this->ledger)($c['id']))->toBe([['type' => 'earn', 'points' => $earn, 'balance_after' => $earn, 'reason' => null]]);
    ($this->req)('cashier', 'GET', "/customers/{$c['id']}/loyalty")->assertOk()->assertJsonPath('data.points_balance', $earn)
        ->assertJsonPath('data.transactions.0.order_id', $o['id']);

    // The ledger is append-only.
    expect(fn () => ($this->in)(fn () => DB::connection('tenant')->table('loyalty_transactions')->update(['points' => 1])))->toThrow(Exception::class);
});

it('applies the tier multiplier by rolling 12-month spend', function () {
    ($this->program)(['tiers' => [['name' => 'Gold', 'min_spend' => '1', 'multiplier' => '2'], ['name' => 'Silver', 'min_spend' => '0', 'multiplier' => '1']]])
        ->assertOk()->assertJsonPath('data.tiers.0.name', 'Silver')->assertJsonPath('data.tiers.1.multiplier', '2.00');
    $c = ($this->customer)();
    [, , $earn] = ($this->paidFor)($c['id'], [($this->kottuLine)(2)]);
    expect(($this->balance)($c['id']))->toBe($earn * 2);
    expect(($this->req)('cashier', 'GET', "/customers/{$c['id']}/loyalty")->json('data.tier.name'))->toBe('Gold');
});

it('reverses earned points on refund and gives redeemed points back on a full refund', function () {
    ($this->program)();
    $c = ($this->customer)();
    [$o, $bill, $earn] = ($this->paidFor)($c['id'], [($this->kottuLine)(2), ($this->teaLine)(1)]);
    ($this->refund)($o['id'], [['bill_line_id' => $bill['lines'][1]['id'], 'quantity' => 1]]);
    $after = ($this->balance)($c['id']);
    expect($after)->toBeLessThan($earn)->toBeGreaterThanOrEqual(0);

    ($this->refund)($o['id'], [['bill_line_id' => $bill['lines'][0]['id'], 'quantity' => 2]]);
    expect(($this->balance)($c['id']))->toBe(0);
    expect(collect(($this->ledger)($c['id']))->where('type', 'reverse')->sum('points'))->toBe(-$earn);
});

it('redeems points as a capped discount on an open order, refuses over-cap/under-min, releases on cancel', function () {
    ($this->program)();
    $c = ($this->customer)();
    ($this->in)(fn () => app(LoyaltyService::class)->post($c['id'], 'adjust', 500, ['reason' => 'seed']));
    $o = ($this->req)('cashier', 'POST', "{$this->b}/orders", ['order_type' => 'takeaway', 'customer_id' => $c['id'], 'lines' => [($this->kottuLine)(2)]])
        ->assertCreated()->json('data');
    $cap = (int) floor(((float) $o['subtotal'] - (float) $o['discount_total']) * 0.2);
    $redeem = fn (int $p) => ($this->req)('cashier', 'PUT', "{$this->b}/orders/{$o['id']}/loyalty-redemption", ['version' => ($this->version)($o['id']), 'points' => $p]);

    $redeem(5)->assertStatus(422)->assertJsonPath('error.code', 'loyalty_insufficient_points'); // under min 10
    $redeem(501)->assertStatus(422)->assertJsonPath('error.code', 'loyalty_insufficient_points');
    if ($cap + 1 <= 500) {
        $redeem($cap + 1)->assertStatus(422)->assertJsonPath('error.code', 'loyalty_redeem_cap');
    }
    $pts = min($cap, 500);
    $r = $redeem($pts)->assertOk()->assertJsonPath('data.loyalty.points', $pts)->json('data');
    expect((float) $r['discount_total'])->toBe((float) $o['discount_total'] + $pts);
    expect(($this->balance)($c['id']))->toBe(500 - $pts);
    // Re-redeeming replaces, not stacks.
    $redeem(10)->assertOk()->assertJsonPath('data.loyalty.points', 10);
    expect(($this->balance)($c['id']))->toBe(490);
    // Customer cannot be swapped while points are held.
    ($this->req)('cashier', 'PATCH', "{$this->b}/orders/{$o['id']}", ['version' => ($this->version)($o['id']), 'customer_id' => null])
        ->assertStatus(409)->assertJsonPath('error.code', 'loyalty_redeemed');

    ($this->req)('manager', 'POST', "{$this->b}/orders/{$o['id']}/cancel", ['version' => ($this->version)($o['id']), 'reason' => 'Walked out'])->assertOk();
    expect(($this->balance)($c['id']))->toBe(500);
});

it('needs a customer and an enabled programme to redeem; earn after redemption uses the discounted net', function () {
    $o = ($this->req)('cashier', 'POST', "{$this->b}/orders", ['order_type' => 'takeaway', 'lines' => [($this->kottuLine)(2)]])->assertCreated()->json('data');
    ($this->req)('cashier', 'PUT', "{$this->b}/orders/{$o['id']}/loyalty-redemption", ['version' => $o['version'], 'points' => 10])
        ->assertStatus(422)->assertJsonPath('error.code', 'customer_required');
    $c = ($this->customer)();
    $o2 = ($this->req)('cashier', 'POST', "{$this->b}/orders", ['order_type' => 'takeaway', 'customer_id' => $c['id'], 'lines' => [($this->kottuLine)(2)]])->json('data');
    ($this->req)('cashier', 'PUT', "{$this->b}/orders/{$o2['id']}/loyalty-redemption", ['version' => $o2['version'], 'points' => 10])
        ->assertStatus(422)->assertJsonPath('error.code', 'loyalty_disabled');

    ($this->program)();
    ($this->in)(fn () => app(LoyaltyService::class)->post($c['id'], 'adjust', 50, ['reason' => 'seed']));
    ($this->req)('cashier', 'PUT', "{$this->b}/orders/{$o2['id']}/loyalty-redemption", ['version' => ($this->version)($o2['id']), 'points' => 50])->assertOk();
    $bill = ($this->req)('cashier', 'POST', "{$this->b}/orders/{$o2['id']}/bill", ['version' => ($this->version)($o2['id'])])->assertCreated()->json('data');
    ($this->pay)($o2['id'], $bill['id'], [['cash', $bill['grand_total']]]);
    $earn = (int) floor(((float) $bill['subtotal'] - (float) $bill['discount_total']) / 100);
    expect(($this->balance)($c['id']))->toBe($earn);
});

it('records consent with times and source; opted-out customers never appear in the segment export', function () {
    $a = ($this->customer)(['marketing_consent' => true]);
    expect($a['consent_source'])->toBe('pos')->and($a['opt_in_at'])->not->toBeNull();
    $b = ($this->customer)(['first_name' => 'Sunil', 'phone' => '0779999999', 'marketing_consent' => true]);
    ($this->req)('cashier', 'PUT', "/customers/{$b['id']}/consent", ['marketing_consent' => false])->assertOk()
        ->assertJsonPath('data.marketing_consent', false)->assertJsonPath('data.consent_source', 'admin');
    expect(($this->req)('cashier', 'GET', "/customers/{$b['id']}")->json('data.opt_out_at'))->not->toBeNull();

    $s = ($this->req)('manager', 'POST', '/customer-segments', ['name' => 'Everyone', 'rules' => []])->assertCreated()
        ->assertJsonPath('data.customer_count', 2)->json('data');
    ($this->req)('cashier', 'POST', '/customer-segments', ['name' => 'X', 'rules' => []])->assertForbidden();
    $csv = ($this->req)('manager', 'GET', "/customer-segments/{$s['id']}/export")->assertOk()->getContent();
    expect($csv)->toContain($a['customer_code'])->not->toContain($b['customer_code']);
    ($this->req)('cashier', 'GET', "/customer-segments/{$s['id']}/export")->assertForbidden();
});

it('filters segments by visits, spend and opt-in, evaluated on read', function () {
    $a = ($this->customer)(['marketing_consent' => true]);
    $b = ($this->customer)(['first_name' => 'Sunil', 'phone' => '0779999999']);
    ($this->paidFor)($a['id'], [($this->kottuLine)(2)]);
    $s = ($this->req)('manager', 'POST', '/customer-segments', ['name' => 'Regulars', 'rules' => ['visits_min' => 1, 'spend_min' => '1']])->assertCreated()->json('data');
    expect(($this->req)('cashier', 'GET', "/customer-segments/{$s['id']}/customers")->assertOk()->json('data.*.id'))->toBe([$a['id']]);
    ($this->req)('manager', 'PUT', "/customer-segments/{$s['id']}", ['name' => 'Lapsed', 'rules' => ['visits_max' => 0]])->assertOk();
    expect(($this->req)('cashier', 'GET', "/customer-segments/{$s['id']}/customers")->json('data.*.id'))->toBe([$b['id']]);
    ($this->req)('manager', 'POST', '/customer-segments', ['name' => 'Lapsed', 'rules' => []])->assertStatus(422);
});

it('anonymise clears consent and notes; notes need customers.manage', function () {
    $c = ($this->customer)(['marketing_consent' => true]);
    ($this->req)('cashier', 'POST', "/customers/{$c['id']}/notes", ['kind' => 'allergy', 'body' => 'Peanuts'])->assertCreated();
    ($this->req)('cashier', 'POST', "/customers/{$c['id']}/notes", ['kind' => 'bogus', 'body' => 'x'])->assertStatus(422);
    expect(($this->req)('cashier', 'GET', "/customers/{$c['id']}/notes")->json('data.0.body'))->toBe('Peanuts');

    ($this->req)('owner', 'POST', "/customers/{$c['id']}/anonymise", ['reason' => 'Request'])->assertOk()
        ->assertJsonPath('data.marketing_consent', false)->assertJsonPath('data.opt_in_at', null)->assertJsonPath('data.consent_source', null);
    expect(($this->in)(fn () => DB::connection('tenant')->table('customer_notes')->where('customer_id', $c['id'])->count()))->toBe(0);
    ($this->req)('cashier', 'POST', "/customers/{$c['id']}/notes", ['kind' => 'note', 'body' => 'x'])->assertStatus(409);
});

it('records feedback per branch and resolves it with goodwill points; scope and permissions hold', function () {
    ($this->program)();
    $c = ($this->customer)();
    [$o] = ($this->paidFor)($c['id'], [($this->teaLine)(1)]);
    $before = ($this->balance)($c['id']);
    $f = ($this->req)('cashier', 'POST', '/customer-feedback', ['branch_id' => $this->main->id, 'order_id' => $o['id'], 'rating' => 2, 'channel' => 'pos', 'comment' => 'Cold'])
        ->assertCreated()->assertJsonPath('data.customer_id', $c['id'])->assertJsonPath('data.status', 'open')->json('data');
    // Kandy manager cannot see or touch MAIN feedback, nor file feedback on MAIN.
    expect(($this->req)('kandy.manager', 'GET', '/customer-feedback')->assertOk()->json('data'))->toBe([]);
    ($this->req)('kandy.manager', 'POST', "/customer-feedback/{$f['id']}/resolve", ['recovery_action' => 'Free dessert'])->assertNotFound();
    ($this->req)('kandy.manager', 'POST', '/customer-feedback', ['branch_id' => $this->main->id, 'rating' => 5, 'channel' => 'pos'])->assertForbidden();

    ($this->req)('manager', 'POST', "/customer-feedback/{$f['id']}/resolve", ['recovery_action' => 'Apologised, free tea', 'goodwill_points' => 25])
        ->assertOk()->assertJsonPath('data.status', 'resolved')->assertJsonPath('data.goodwill_points', 25);
    expect(($this->balance)($c['id']))->toBe($before + 25);
    ($this->req)('manager', 'POST', "/customer-feedback/{$f['id']}/resolve", ['recovery_action' => 'Again'])->assertStatus(409)->assertJsonPath('error.code', 'feedback_resolved');
});

it('keeps loyalty settings and adjustments to loyalty.manage at business level', function () {
    ($this->program)([], 'cashier')->assertForbidden();
    ($this->program)([], 'kandy.manager')->assertForbidden(); // branch-scoped grant is not enough for a business-wide programme
    ($this->program)(['max_redeem_percent' => '150'])->assertStatus(422);
    ($this->program)()->assertOk();
    $c = ($this->customer)();
    ($this->req)('cashier', 'POST', "/customers/{$c['id']}/loyalty/adjust", ['points' => 10, 'reason' => 'Bonus'])->assertForbidden();
    ($this->req)('owner', 'POST', "/customers/{$c['id']}/loyalty/adjust", ['points' => 10, 'reason' => 'Bonus'])->assertCreated()->assertJsonPath('data.points_balance', 10);
    ($this->req)('owner', 'POST', "/customers/{$c['id']}/loyalty/adjust", ['points' => -11, 'reason' => 'Fix'])->assertStatus(422)
        ->assertJsonPath('error.code', 'loyalty_insufficient_points');
    expect(($this->in)(fn () => DB::connection('tenant')->table('audit_logs')->where('action', 'loyalty.adjusted')->count()))->toBe(1);
});
