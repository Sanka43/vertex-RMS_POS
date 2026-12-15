<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Setup.php';

beforeEach(function () {
    m4Setup($this);
    $this->b = "/branches/{$this->main->id}";
});

function paidOrder(object $t, string $tableKey = 'T1'): array
{
    [$o, $bill] = ($t->billed)(['order_type' => 'dine_in', 'table_id' => $t->ids[$tableKey], 'lines' => [($t->kottuLine)(), ($t->teaLine)(2)]]);
    ($t->req)('cashier', 'POST', "{$t->b}/bills/{$bill['id']}/payments", ['version' => $o['version'] + 1,
        'payments' => [['method' => 'cash', 'amount' => $bill['grand_total']]]])->assertCreated();

    return [$o, $bill];
}

it('limits cashiers and makes kitchen read-only (spec 6.5)', function () {
    [$o, $bill] = paidOrder($this);
    $id = $o['id'];
    ($this->req)('cashier', 'POST', "{$this->b}/orders/$id/refunds", ['method' => 'cash', 'reason' => 'Cold food', 'amount' => '10'])->assertForbidden();
    $pay = ($this->in)(fn () => DB::connection('tenant')->table('payments')->value('id'));
    ($this->req)('cashier', 'POST', "{$this->b}/payments/$pay/void", ['reason' => 'Wrong amount'])->assertForbidden();
    ($this->req)('cashier', 'POST', "{$this->b}/orders/$id/cancel", ['version' => 1, 'reason' => 'Walked out'])->assertForbidden();

    $open = ($this->req)('cashier', 'POST', "{$this->b}/orders", ['order_type' => 'takeaway', 'lines' => [($this->kottuLine)()]])->json('data');
    ($this->req)('cashier', 'PUT', "{$this->b}/orders/{$open['id']}/discount", ['version' => $open['version'], 'type' => 'percent', 'value' => '10.01', 'reason' => 'Friend'])
        ->assertForbidden();
    ($this->req)('cashier', 'PUT', "{$this->b}/orders/{$open['id']}/discount", ['version' => $open['version'], 'type' => 'fixed', 'value' => '291', 'reason' => 'Friend'])
        ->assertForbidden();
    ($this->req)('manager', 'PUT', "{$this->b}/orders/{$open['id']}/discount", ['version' => $open['version'], 'type' => 'percent', 'value' => '50', 'reason' => 'Owner friend'])
        ->assertOk()->assertJsonPath('data.discount_total', '1450.00');
    ($this->req)('manager', 'PUT', "{$this->b}/orders/{$open['id']}/discount", ['version' => $open['version'] + 1, 'type' => 'percent', 'value' => '101', 'reason' => 'Too much'])
        ->assertStatus(422)->assertJsonPath('error.code', 'discount_exceeds_limit');

    foreach ([['GET', '/orders'], ['GET', "/orders/$id"], ['GET', "/bills/{$bill['id']}"], ['GET', "/bills/{$bill['id']}/receipt"],
        ['GET', "/orders/$id/refunds"], ['GET', '/pos/tables']] as [$m, $u]) {
        ($this->req)('kitchen', $m, $this->b.$u)->assertOk();
    }
    foreach ([['POST', '/orders', ['order_type' => 'takeaway']], ['PATCH', "/orders/{$open['id']}", ['version' => 1]],
        ['POST', "/orders/{$open['id']}/lines", ['version' => 1, 'lines' => [($this->teaLine)()]]],
        ['POST', "/orders/{$open['id']}/bill", ['version' => 1]], ['POST', "/orders/{$open['id']}/cancel", ['version' => 1, 'reason' => 'xxx']],
        ['PUT', "/orders/{$open['id']}/discount", ['version' => 1, 'type' => null]], ['POST', "/bills/{$bill['id']}/payments", ['version' => 1, 'payments' => []]],
        ['POST', "/payments/$pay/void", ['reason' => 'xxx']], ['POST', "/orders/$id/refunds", ['method' => 'cash', 'reason' => 'xxx', 'amount' => 1]],
        ['POST', "/orders/$id/reopen", ['version' => 1, 'reason' => 'xxx']]] as [$m, $u, $body]) {
        ($this->req)('kitchen', $m, $this->b.$u, $body)->assertForbidden();
    }
});

it('scopes orders to the branch (spec 6.6)', function () {
    [$o, $bill] = paidOrder($this);
    $k = "/branches/{$this->kandy->id}";
    ($this->req)('kandy.manager', 'GET', "{$this->b}/orders")->assertForbidden();
    ($this->req)('kandy.manager', 'GET', "{$this->b}/orders/{$o['id']}")->assertForbidden();
    ($this->req)('kandy.manager', 'GET', "$k/orders/{$o['id']}")->assertNotFound();
    ($this->req)('kandy.manager', 'GET', "$k/bills/{$bill['id']}/receipt")->assertNotFound();
    ($this->req)('kandy.manager', 'POST', "$k/orders/{$o['id']}/refunds", ['method' => 'cash', 'reason' => 'xxx', 'amount' => 1])->assertNotFound();
    // A MAIN table id on a KANDY order is a validation error, not a 404 or a leak.
    ($this->req)('kandy.manager', 'POST', "$k/orders", ['order_type' => 'dine_in', 'table_id' => $this->ids['T1']])
        ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    ($this->req)('kandy.manager', 'POST', "$k/orders", ['order_type' => 'dine_in', 'table_id' => $this->ids['K1']])->assertCreated();
    expect(($this->req)('owner', 'GET', "$k/orders")->assertOk()->json('meta.total'))->toBe(1);
    expect(($this->req)('owner', 'GET', "{$this->b}/orders")->json('meta.total'))->toBe(1);
});

it('refunds lines, then amounts, and blocks over-refund (spec 6.7)', function () {
    [$o, $bill] = paidOrder($this);
    $u = "{$this->b}/orders/{$o['id']}/refunds";
    $kottu = $bill['lines'][0];
    ($this->req)('manager', 'POST', $u, ['method' => 'cash', 'reason' => 'Cold food', 'lines' => [['bill_line_id' => $kottu['id'], 'quantity' => 3]]])
        ->assertStatus(422)->assertJsonPath('error.code', 'refund_quantity_exceeded');
    $r = ($this->req)('manager', 'POST', $u, ['method' => 'cash', 'reason' => 'Cold food', 'lines' => [['bill_line_id' => $kottu['id'], 'quantity' => 1]]],
        ['Idempotency-Key' => ($this->uuid)()])->assertCreated()->json('data');
    expect($r['refund']['amount'])->toBe('1711.00')->and($r['order_status'])->toBe('partially_refunded')->and($r['refunded_total'])->toBe('1711.00');
    ($this->req)('manager', 'POST', $u, ['method' => 'card', 'reason' => 'Overcharged', 'amount' => '500'])->assertStatus(422)
        ->assertJsonPath('error.code', 'validation_failed'); // card needs a reference
    ($this->req)('manager', 'POST', $u, ['method' => 'card', 'reference' => '4821', 'reason' => 'Overcharged', 'amount' => '500.00'])->assertCreated();
    ($this->req)('manager', 'POST', $u, ['method' => 'cash', 'reason' => 'Both', 'amount' => '1', 'lines' => [['bill_line_id' => $kottu['id'], 'quantity' => 1]]])
        ->assertStatus(422);
    // Left: 4012.00 - 1711.00 - 500.00 = 1801.00
    ($this->req)('owner', 'POST', $u, ['method' => 'cash', 'reason' => 'Too much', 'amount' => '1801.01'])
        ->assertStatus(422)->assertJsonPath('error.code', 'refund_exceeds_paid');
    $last = ($this->req)('owner', 'POST', $u, ['method' => 'cash', 'reason' => 'Rest', 'amount' => '1801.00'])->assertCreated();
    expect($last->json('data.order_status'))->toBe('refunded');
    ($this->req)('owner', 'POST', $u, ['method' => 'cash', 'reason' => 'More', 'amount' => '1'])->assertStatus(422)->assertJsonPath('error.code', 'order_not_refundable');
    expect(($this->req)('kitchen', 'GET', $u)->json('data'))->toHaveCount(3);
    expect(($this->req)('kitchen', 'GET', "{$this->b}/bills/{$bill['id']}/receipt")->json('data.refunds'))->toHaveCount(3);
});

it('reopens a bill without payments only (spec 6.8)', function () {
    [$o, $bill] = ($this->billed)(['order_type' => 'dine_in', 'table_id' => $this->ids['T1'], 'lines' => [($this->teaLine)()]]);
    ($this->req)('cashier', 'POST', "{$this->b}/orders/{$o['id']}/reopen", ['version' => 2, 'reason' => 'Dessert'])->assertForbidden();
    ($this->req)('cashier', 'POST', "{$this->b}/orders/{$o['id']}/lines", ['version' => 2, 'lines' => [($this->teaLine)()]])
        ->assertStatus(422)->assertJsonPath('error.code', 'order_not_open');
    $re = ($this->req)('manager', 'POST', "{$this->b}/orders/{$o['id']}/reopen", ['version' => 2, 'reason' => 'Dessert'])->assertOk()->json('data');
    expect($re['status'])->toBe('open')->and($re['bill'])->toBeNull();
    ($this->req)('cashier', 'GET', "{$this->b}/bills/{$bill['id']}")->assertOk()->assertJsonPath('data.status', 'void');
    ($this->req)('cashier', 'POST', "{$this->b}/bills/{$bill['id']}/receipt/printed")->assertStatus(422)->assertJsonPath('error.code', 'bill_void');
    ($this->req)('cashier', 'POST', "{$this->b}/bills/{$bill['id']}/payments", ['version' => 3, 'payments' => [['method' => 'cash', 'amount' => '1']]])
        ->assertStatus(422)->assertJsonPath('error.code', 'bill_not_payable');

    $bill2 = ($this->req)('cashier', 'POST', "{$this->b}/orders/{$o['id']}/bill", ['version' => 3])->assertCreated()->json('data');
    expect(substr($bill2['bill_number'], -4))->toBe('0002');
    ($this->req)('cashier', 'POST', "{$this->b}/bills/{$bill2['id']}/payments", ['version' => 4, 'payments' => [['method' => 'card', 'amount' => '100', 'reference' => '1']]])
        ->assertCreated()->assertJsonPath('data.order_status', 'billed');
    ($this->req)('manager', 'POST', "{$this->b}/orders/{$o['id']}/reopen", ['version' => 5, 'reason' => 'Dessert'])
        ->assertStatus(422)->assertJsonPath('error.code', 'bill_not_reopenable');
    ($this->req)('manager', 'POST', "{$this->b}/orders/{$o['id']}/cancel", ['version' => 5, 'reason' => 'Walked'])
        ->assertStatus(422)->assertJsonPath('error.code', 'order_not_cancellable');

    // Void the card payment, then cancel works and frees the table.
    $pay = ($this->in)(fn () => DB::connection('tenant')->table('payments')->value('id'));
    ($this->req)('manager', 'POST', "{$this->b}/payments/$pay/void", ['reason' => 'Wrong card'])->assertOk()->assertJsonPath('data.bill.balance_due', '295.00');
    ($this->req)('manager', 'POST', "{$this->b}/payments/$pay/void", ['reason' => 'Wrong card'])->assertStatus(422)->assertJsonPath('error.code', 'payment_already_void');
    ($this->req)('manager', 'POST', "{$this->b}/orders/{$o['id']}/cancel", ['version' => 6, 'reason' => 'Walked'])->assertOk()->assertJsonPath('data.status', 'cancelled');
    expect(($this->in)(fn () => DB::connection('tenant')->table('dining_tables')->where('id', $this->ids['T1'])->value('status')))->toBe('available');
});

it('returns 409 on stale versions and replays idempotent writes (spec 6.9)', function () {
    $o = ($this->req)('cashier', 'POST', "{$this->b}/orders", ['order_type' => 'takeaway'])->json('data');
    ($this->req)('cashier', 'POST', "{$this->b}/orders/{$o['id']}/lines", ['version' => $o['version'], 'lines' => [($this->teaLine)()]])->assertCreated();
    ($this->req)('cashier', 'POST', "{$this->b}/orders/{$o['id']}/lines", ['version' => $o['version'], 'lines' => [($this->teaLine)()]])
        ->assertStatus(409)->assertJsonPath('error.code', 'order_version_conflict');

    $key = ($this->uuid)();
    $body = ['order_type' => 'dine_in', 'table_id' => $this->ids['T3'], 'lines' => [($this->teaLine)()]];
    $first = ($this->req)('cashier', 'POST', "{$this->b}/orders", $body, ['Idempotency-Key' => $key])->assertCreated();
    $again = ($this->req)('cashier', 'POST', "{$this->b}/orders", $body, ['Idempotency-Key' => $key])->assertCreated();
    expect($again->json('data.id'))->toBe($first->json('data.id'))->and($again->headers->get('Idempotent-Replayed'))->toBe('true');
    ($this->req)('cashier', 'POST', "{$this->b}/orders", ['order_type' => 'takeaway'], ['Idempotency-Key' => $key])
        ->assertStatus(409)->assertJsonPath('error.code', 'idempotency_key_reused');
    expect(($this->in)(fn () => DB::connection('tenant')->table('orders')->count()))->toBe(2);

    // Payment replay: one payment row, same response.
    $bill = ($this->req)('cashier', 'POST', "{$this->b}/orders/{$first->json('data.id')}/bill", ['version' => $first->json('data.version')])->json('data');
    $pk = ($this->uuid)();
    $pay = ['version' => $first->json('data.version') + 1, 'payments' => [['method' => 'cash', 'amount' => $bill['grand_total'], 'tendered' => '1000']]];
    $p1 = ($this->req)('cashier', 'POST', "{$this->b}/bills/{$bill['id']}/payments", $pay, ['Idempotency-Key' => $pk])->assertCreated();
    $p2 = ($this->req)('cashier', 'POST', "{$this->b}/bills/{$bill['id']}/payments", $pay, ['Idempotency-Key' => $pk])->assertCreated();
    expect($p2->json('data.payments.0.id'))->toBe($p1->json('data.payments.0.id'));
    expect(($this->in)(fn () => DB::connection('tenant')->table('payments')->count()))->toBe(1);
    ($this->req)('cashier', 'POST', "{$this->b}/orders", ['order_type' => 'takeaway'], ['Idempotency-Key' => 'not-a-uuid'])->assertStatus(422);
});

it('checks payment rules', function () {
    [$o, $bill] = ($this->billed)(['order_type' => 'takeaway', 'lines' => [($this->teaLine)()]]); // 295.00
    $u = "{$this->b}/bills/{$bill['id']}/payments";
    $v = $o['version'] + 1;
    ($this->req)('cashier', 'POST', $u, ['version' => $v, 'payments' => [['method' => 'card', 'amount' => '295']]])->assertStatus(422)
        ->assertJsonPath('error.code', 'validation_failed');
    ($this->req)('cashier', 'POST', $u, ['version' => $v, 'payments' => [['method' => 'card', 'amount' => '5', 'reference' => '1', 'tendered' => '6']]])
        ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    ($this->req)('cashier', 'POST', $u, ['version' => $v, 'payments' => [['method' => 'card', 'amount' => '200', 'reference' => '1'], ['method' => 'cash', 'amount' => '95.01']]])
        ->assertStatus(422)->assertJsonPath('error.code', 'payment_exceeds_balance');
    ($this->req)('cashier', 'POST', $u, ['version' => $v, 'payments' => [['method' => 'cash', 'amount' => '100', 'tendered' => '50']]])
        ->assertStatus(422)->assertJsonPath('error.code', 'tendered_too_low');
    ($this->req)('cashier', 'POST', $u, ['version' => $v, 'payments' => [['method' => 'cash', 'amount' => '0.001']]])->assertStatus(422);
    $p = ($this->req)('cashier', 'POST', $u, ['version' => $v, 'payments' => [['method' => 'cash', 'amount' => '95']]])->assertCreated()->json('data');
    expect($p['payments'][0]['tendered'])->toBe('95.00')->and($p['payments'][0]['change_due'])->toBe('0.00')->and($p['order_status'])->toBe('billed');
    ($this->req)('cashier', 'POST', $u, ['version' => $v + 1, 'payments' => [['method' => 'card', 'amount' => '200', 'reference' => '77']]])
        ->assertCreated()->assertJsonPath('data.order_status', 'paid');
    $pay = ($this->in)(fn () => DB::connection('tenant')->table('payments')->value('id'));
    ($this->req)('manager', 'POST', "{$this->b}/payments/$pay/void", ['reason' => 'Late'])->assertStatus(422)->assertJsonPath('error.code', 'bill_already_paid');
});

it('checks order and line rules', function () {
    $o = ($this->req)('cashier', 'POST', "{$this->b}/orders", ['order_type' => 'dine_in', 'table_id' => $this->ids['T1']])->assertCreated()->json('data');
    ($this->req)('cashier', 'POST', "{$this->b}/orders", ['order_type' => 'dine_in', 'table_id' => $this->ids['T1']])
        ->assertStatus(422)->assertJsonPath('error.code', 'table_unavailable');
    ($this->req)('cashier', 'POST', "{$this->b}/orders", ['order_type' => 'takeaway', 'table_id' => $this->ids['T2']])->assertStatus(422);
    ($this->req)('cashier', 'POST', "{$this->b}/orders", ['order_type' => 'takeaway', 'lines' => [['item_variant_id' => $this->ids['kottu'], 'quantity' => 1]]])
        ->assertStatus(422)->assertJsonPath('error.code', 'modifier_selection_invalid');
    ($this->req)('cashier', 'POST', "{$this->b}/orders", ['order_type' => 'takeaway', 'lines' => [($this->teaLine)(), ['item_variant_id' => $this->ids['tea'], 'quantity' => 1, 'modifier_option_ids' => [$this->ids['egg']]]]])
        ->assertStatus(422)->assertJsonPath('error.code', 'modifier_selection_invalid');
    ($this->req)('cashier', 'POST', "{$this->b}/orders", ['order_type' => 'takeaway', 'lines' => [['item_variant_id' => ($this->uuid)(), 'quantity' => 1]]])
        ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    expect(($this->in)(fn () => DB::connection('tenant')->table('orders')->count()))->toBe(1); // failed creates roll back

    // Move table: T1 freed, T2 occupied.
    $o = ($this->req)('cashier', 'PATCH', "{$this->b}/orders/{$o['id']}", ['version' => 1, 'table_id' => $this->ids['T2'], 'guest_count' => 3])->assertOk()->json('data');
    $status = fn ($k) => ($this->in)(fn () => DB::connection('tenant')->table('dining_tables')->where('id', $this->ids[$k])->value('status'));
    expect([$status('T1'), $status('T2'), $o['guest_count']])->toBe(['available', 'occupied', 3]);
    $tables = collect(($this->req)('cashier', 'GET', "{$this->b}/pos/tables")->json('data'))->pluck('tables')->flatten(1)->keyBy('code');
    expect($tables['T2']['open_order']['id'])->toBe($o['id'])->and($tables['T1']['open_order'])->toBeNull();

    // Line void: own fresh line OK; someone else's old line needs orders.cancel.
    $o = ($this->req)('cashier', 'POST', "{$this->b}/orders/{$o['id']}/lines", ['version' => $o['version'], 'lines' => [($this->teaLine)(), ($this->teaLine)()]])->json('data');
    $o = ($this->req)('cashier', 'POST', "{$this->b}/orders/{$o['id']}/lines/{$o['lines'][0]['id']}/void", ['version' => $o['version'], 'reason' => 'Changed mind'])
        ->assertOk()->json('data');
    expect($o['subtotal'])->toBe('250.00');
    ($this->req)('cashier', 'POST', "{$this->b}/orders/{$o['id']}/lines/{$o['lines'][0]['id']}/void", ['version' => $o['version'], 'reason' => 'Again'])
        ->assertStatus(422)->assertJsonPath('error.code', 'line_already_voided');
    $this->travel(10)->minutes();
    ($this->req)('kandy.manager', 'GET', '/auth/me'); // unrelated user stays logged in
    $o2 = ($this->req)('owner', 'POST', "{$this->b}/orders/{$o['id']}/lines", ['version' => $o['version'], 'lines' => [($this->teaLine)()]])->json('data');
    $this->travel(10)->minutes();
    ($this->req)('cashier', 'POST', "{$this->b}/orders/{$o['id']}/lines/{$o2['lines'][2]['id']}/void", ['version' => $o2['version'], 'reason' => 'Not mine'])->assertForbidden();
    ($this->req)('cashier', 'POST', "{$this->b}/orders/{$o['id']}/lines/{$o['lines'][1]['id']}/void", ['version' => $o2['version'], 'reason' => 'Mine'])->assertOk();

    // Unavailable at MAIN (large lime juice) is item_unavailable.
    $lime = ($this->in)(fn () => DB::connection('tenant')->table('branch_menu_prices')->where('branch_id', $this->main->id)->where('is_available', false)->value('item_variant_id'));
    ($this->req)('cashier', 'POST', "{$this->b}/orders", ['order_type' => 'takeaway', 'lines' => [['item_variant_id' => $lime, 'quantity' => 1]]])
        ->assertStatus(422)->assertJsonPath('error.code', 'item_unavailable');
    ($this->req)('cashier', 'POST', "{$this->b}/orders/{$o['id']}/bill", ['version' => 1])->assertStatus(409);
});

it('audits every write and keeps history tables append-only (spec 6.10)', function () {
    $before = ($this->auditCount)();
    [$o, $bill] = paidOrder($this);
    // create + 2 lines + table occupied, bill + order billed, payment + bill applied + order paid + table freed
    expect(($this->auditCount)() - $before)->toBeGreaterThanOrEqual(9);
    foreach (['order_created' => 'created', 'line_added' => 'line_added', 'billed' => 'billed', 'paid' => 'paid'] as $action) {
        expect(($this->in)(fn () => DB::connection('tenant')->table('audit_logs')->where('action', $action)->count()))->toBeGreaterThanOrEqual(1);
    }
    ($this->req)('manager', 'POST', "{$this->b}/orders/{$o['id']}/refunds", ['method' => 'cash', 'reason' => 'Cold', 'amount' => '10'])->assertCreated();

    foreach (['bill_lines', 'bill_taxes', 'refunds', 'refund_lines', 'order_status_history'] as $table) {
        foreach (["UPDATE $table SET created_at = created_at", "DELETE FROM $table"] as $sql) {
            expect(fn () => ($this->in)(fn () => DB::connection('tenant')->statement($sql)))->toThrow(QueryException::class);
        }
    }
    expect(fn () => ($this->in)(fn () => DB::connection('tenant')->table('bills')->update(['grand_total' => 1])))->toThrow(QueryException::class);
    expect(fn () => ($this->in)(fn () => DB::connection('tenant')->table('payments')->delete()))->toThrow(QueryException::class);
    expect(fn () => ($this->in)(fn () => DB::connection('tenant')->table('orders')->delete()))->toThrow(QueryException::class);
});

it('purges idempotency keys older than 24 hours', function () {
    ($this->req)('cashier', 'POST', "{$this->b}/orders", ['order_type' => 'takeaway'], ['Idempotency-Key' => ($this->uuid)()])->assertCreated();
    $count = fn () => ($this->in)(fn () => DB::connection('tenant')->table('idempotency_keys')->count());
    $this->artisan('rms:idempotency:purge')->assertSuccessful();
    expect($count())->toBe(1);
    $this->travel(25)->hours();
    $this->artisan('rms:idempotency:purge')->assertSuccessful();
    expect($count())->toBe(0);
});

it('reports refunded_quantity per bill line after partial refunds', function () {
    [$o, $bill] = paidOrder($this);
    $u = "{$this->b}/orders/{$o['id']}/refunds";
    $tea = $bill['lines'][1];
    expect($tea['refunded_quantity'])->toBe('0.000');
    foreach ([1, 1] as $q) {
        ($this->req)('manager', 'POST', $u, ['method' => 'cash', 'reason' => 'Spilled', 'lines' => [['bill_line_id' => $tea['id'], 'quantity' => $q]]])->assertCreated();
    }
    $lines = collect(($this->req)('cashier', 'GET', "{$this->b}/bills/{$bill['id']}")->assertOk()->json('data.lines'))->keyBy('id');
    expect($lines[$tea['id']]['refunded_quantity'])->toBe('2.000')->and($lines[$bill['lines'][0]['id']]['refunded_quantity'])->toBe('0.000');
    $orderLines = collect(($this->req)('cashier', 'GET', "{$this->b}/orders/{$o['id']}")->assertOk()->json('data.bill.lines'))->keyBy('id');
    expect($orderLines[$tea['id']]['refunded_quantity'])->toBe('2.000');
});
