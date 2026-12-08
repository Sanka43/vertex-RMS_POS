<?php

use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Setup.php';

beforeEach(function () {
    m4Setup($this);
    $this->b = "/branches/{$this->main->id}";
    $this->twoKottu = fn (string $who = 'cashier') => ($this->req)($who, 'POST', "{$this->b}/orders",
        ['order_type' => 'takeaway', 'lines' => [($this->kottuLine)(1), ($this->kottuLine)(1)]])->assertCreated()->json('data');
});

it('stops a cashier stacking line and order discounts past the approval limit (D8)', function () {
    $o = ($this->twoKottu)();
    expect($o['subtotal'])->toBe('2900.00');
    [$a, $b] = array_column($o['lines'], 'id');
    $v = $o['version'];
    foreach ([$a, $b] as $line) {
        ($this->req)('cashier', 'PUT', "{$this->b}/orders/{$o['id']}/lines/$line/discount", ['version' => $v++, 'type' => 'percent', 'value' => '10', 'reason' => 'Regular'])->assertOk();
    }
    // 290 line discounts + 10% of 2610 = 551 = 19% of the subtotal.
    ($this->req)('cashier', 'PUT', "{$this->b}/orders/{$o['id']}/discount", ['version' => $v, 'type' => 'percent', 'value' => '10', 'reason' => 'Regular'])
        ->assertForbidden();
    ($this->req)('manager', 'PUT', "{$this->b}/orders/{$o['id']}/discount", ['version' => $v, 'type' => 'percent', 'value' => '10', 'reason' => 'Regular'])
        ->assertOk()->assertJsonPath('data.discount_total', '551.00');
});

it('stops a cashier raising a fixed discount percent by voiding lines (D8)', function () {
    $o = ($this->twoKottu)();
    ($this->req)('cashier', 'PUT', "{$this->b}/orders/{$o['id']}/discount", ['version' => $o['version'], 'type' => 'fixed', 'value' => '290', 'reason' => 'Regular'])->assertOk();
    $line = $o['lines'][0]['id'];
    // 290 on 1450 would be 20%.
    ($this->req)('cashier', 'POST', "{$this->b}/orders/{$o['id']}/lines/$line/void", ['version' => $o['version'] + 1, 'reason' => 'Changed mind'])->assertForbidden();
    ($this->req)('manager', 'POST', "{$this->b}/orders/{$o['id']}/lines/$line/void", ['version' => $o['version'] + 1, 'reason' => 'Changed mind'])
        ->assertOk()->assertJsonPath('data.discount_total', '290.00');
});

it('still lets a cashier void a line when the discount percent does not rise', function () {
    $o = ($this->twoKottu)();
    ($this->req)('cashier', 'PUT', "{$this->b}/orders/{$o['id']}/discount", ['version' => $o['version'], 'type' => 'percent', 'value' => '10', 'reason' => 'Regular'])->assertOk();
    ($this->req)('cashier', 'POST', "{$this->b}/orders/{$o['id']}/lines/{$o['lines'][0]['id']}/void", ['version' => $o['version'] + 1, 'reason' => 'Changed mind'])
        ->assertOk()->assertJsonPath('data.discount_total', '145.00');
});

it('reuses an expired, not yet purged idempotency key instead of failing with a 500', function () {
    $key = ($this->uuid)();
    ($this->req)('cashier', 'POST', "{$this->b}/orders", ['order_type' => 'takeaway'], ['Idempotency-Key' => $key])->assertCreated();
    ($this->in)(fn () => DB::connection('tenant')->table('idempotency_keys')->update(['created_at' => now()->subHours(25)]));

    ($this->req)('cashier', 'POST', "{$this->b}/orders", ['order_type' => 'takeaway', 'note' => 'new'], ['Idempotency-Key' => $key])
        ->assertCreated()->assertHeaderMissing('Idempotent-Replayed')->assertJsonPath('data.note', 'new');
    expect(($this->in)(fn () => DB::connection('tenant')->table('idempotency_keys')->count()))->toBe(1);
});

it('keeps idempotency keys per user and per branch', function () {
    $key = ($this->uuid)();
    $first = ($this->req)('owner', 'POST', "{$this->b}/orders", ['order_type' => 'takeaway'], ['Idempotency-Key' => $key])->assertCreated()->json('data.id');
    // Another user with the same key gets their own order, not the owner's response.
    $other = ($this->req)('manager', 'POST', "{$this->b}/orders", ['order_type' => 'takeaway'], ['Idempotency-Key' => $key])->assertCreated();
    expect($other->json('data.id'))->not->toBe($first);
    $other->assertHeaderMissing('Idempotent-Replayed');
    // Same user, same key and body, another branch: 409, never the MAIN order.
    ($this->req)('owner', 'POST', "/branches/{$this->kandy->id}/orders", ['order_type' => 'takeaway'], ['Idempotency-Key' => $key])
        ->assertStatus(409)->assertJsonPath('error.code', 'idempotency_key_reused');
});

it('treats % and _ in the order search as plain text', function () {
    ($this->req)('cashier', 'POST', "{$this->b}/orders", ['order_type' => 'takeaway', 'customer_name' => 'Nimal'])->assertCreated();
    expect(($this->req)('cashier', 'GET', "{$this->b}/orders?search=%25")->assertOk()->json('meta.total'))->toBe(0)
        ->and(($this->req)('cashier', 'GET', "{$this->b}/orders?search=_")->json('meta.total'))->toBe(0)
        ->and(($this->req)('cashier', 'GET', "{$this->b}/orders?search=nim")->json('meta.total'))->toBe(1);
});

it('404s payment, payment void and bill ids from another branch', function () {
    [$o, $bill] = ($this->billed)(['order_type' => 'takeaway', 'lines' => [($this->teaLine)()]]);
    $k = "/branches/{$this->kandy->id}";
    ($this->req)('owner', 'POST', "$k/bills/{$bill['id']}/payments", ['version' => $o['version'] + 1, 'payments' => [['method' => 'cash', 'amount' => '1']]])->assertNotFound();
    ($this->req)('owner', 'POST', "{$this->b}/bills/{$bill['id']}/payments", ['version' => $o['version'] + 1, 'payments' => [['method' => 'card', 'amount' => '1', 'reference' => '1234']]])->assertCreated();
    $pay = ($this->in)(fn () => DB::connection('tenant')->table('payments')->value('id'));
    ($this->req)('owner', 'POST', "$k/payments/$pay/void", ['reason' => 'Wrong'])->assertNotFound();
    ($this->req)('owner', 'GET', "$k/bills/{$bill['id']}")->assertNotFound();
    ($this->req)('owner', 'POST', "$k/bills/{$bill['id']}/receipt/printed")->assertNotFound();
    ($this->req)('owner', 'POST', "$k/orders/{$o['id']}/reopen", ['version' => 1, 'reason' => 'xxx'])->assertNotFound();
});

it('allows the same modifiers on two lines but not twice on one line', function () {
    ($this->twoKottu)();
    ($this->req)('cashier', 'POST', "{$this->b}/orders", ['order_type' => 'takeaway', 'lines' => [($this->kottuLine)(1, [$this->ids['egg']])]])
        ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
});
