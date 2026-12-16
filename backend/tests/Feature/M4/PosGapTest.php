<?php

use App\Modules\Menu\BranchMenuPrice;
use App\Modules\Menu\ItemVariant;
use App\Modules\Pos\Order;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Setup.php';

/** M4 step 6 (Vera): gaps against spec §6 plus Aegis item #7 (numeric(12,2) overflow). */
beforeEach(function () {
    m4Setup($this);
    $this->b = "/branches/{$this->main->id}";
    $this->k = "/branches/{$this->kandy->id}";
    $this->order = fn (string $id, string $who = 'owner') => ($this->req)($who, 'GET', "{$this->b}/orders/$id")->assertOk()->json('data');
    $this->audits = fn (string $action) => ($this->in)(fn () => DB::connection('tenant')->table('audit_logs')->where('action', $action)->count());
});

afterEach(fn () => Carbon::setTestNow());

function setTeaPrice(object $t, string $price): void
{
    ($t->in)(function () use ($t, $price) {
        ItemVariant::query()->whereKey($t->ids['tea'])->update(['base_price' => $price]);
        BranchMenuPrice::query()->where('item_variant_id', $t->ids['tea'])->delete();
    });
}

it('returns 422 amount_too_large instead of a 500 when qty × price overflows numeric(12,2)', function () {
    setTeaPrice($this, '9999999999.99');
    ($this->req)('cashier', 'POST', "{$this->b}/orders", ['order_type' => 'takeaway', 'lines' => [($this->teaLine)(2)]])
        ->assertStatus(422)->assertJsonPath('error.code', 'amount_too_large');
    expect(($this->in)(fn () => Order::query()->count()))->toBe(0); // rolled back, no half order

    // Each line fits, but the order total does not.
    setTeaPrice($this, '6000000000.00');
    $o = ($this->req)('cashier', 'POST', "{$this->b}/orders", ['order_type' => 'takeaway', 'lines' => [($this->teaLine)(1)]])->assertCreated()->json('data');
    ($this->req)('cashier', 'POST', "{$this->b}/orders/{$o['id']}/lines", ['version' => $o['version'], 'lines' => [($this->teaLine)(1)]])
        ->assertStatus(422)->assertJsonPath('error.code', 'amount_too_large');
    expect(($this->order)($o['id'])['lines'])->toHaveCount(1);

    // The largest value that fits is still accepted.
    setTeaPrice($this, '999999.99');
    ($this->unlinkTaxes)($this->ids['teaItem']);
    ($this->req)('cashier', 'POST', "{$this->b}/orders", ['order_type' => 'takeaway', 'lines' => [($this->teaLine)(999)]])
        ->assertCreated()->assertJsonPath('data.lines.0.line_subtotal', '998999990.01');
});

it('restarts order numbers at the branch-timezone midnight, not UTC (spec 6.4)', function () {
    ($this->in)(fn () => $this->main->update(['timezone' => 'Asia/Colombo']));
    $mk = fn () => ($this->req)('cashier', 'POST', "{$this->b}/orders", ['order_type' => 'takeaway'])->assertCreated()->json('data');
    [$day, $next] = [testDay(), testDay(2)];
    $ymd = fn (string $d) => str_replace('-', '', $d);

    Carbon::setTestNow(Carbon::parse($day.' 18:20:00', 'UTC')); // 23:50 in Colombo
    $a = $mk();
    $b = $mk();
    expect([$a['order_number'], $b['order_number'], $a['business_date']])->toBe([$ymd($day).'-0001', $ymd($day).'-0002', $day]);

    Carbon::setTestNow(Carbon::parse($day.' 18:31:00', 'UTC')); // 00:01 next day in Colombo, still $day in UTC
    $c = $mk();
    expect([$c['order_number'], $c['business_date']])->toBe([$ymd($next).'-0001', $next]);

    // Bill numbers follow the same business day.
    $bill = ($this->req)('cashier', 'POST', "{$this->b}/orders/{$c['id']}/lines", ['version' => $c['version'], 'lines' => [($this->teaLine)()]])->json('data');
    ($this->req)('cashier', 'POST', "{$this->b}/orders/{$c['id']}/bill", ['version' => $bill['version']])
        ->assertCreated()->assertJsonPath('data.bill_number', 'B'.$ymd($next).'-0001');
});

it('keeps refunded qty at or below billed qty across several partial refunds', function () {
    [$o, $bill] = ($this->billed)(['order_type' => 'takeaway', 'lines' => [($this->kottuLine)(3), ($this->teaLine)(1)]]);
    ($this->req)('cashier', 'POST', "{$this->b}/bills/{$bill['id']}/payments", ['version' => $o['version'] + 1,
        'payments' => [['method' => 'cash', 'amount' => $bill['grand_total']]]])->assertCreated();
    $u = "{$this->b}/orders/{$o['id']}/refunds";
    $kottu = $bill['lines'][0]['id'];
    $refund = fn (int $qty) => ($this->req)('manager', 'POST', $u, ['method' => 'cash', 'reason' => 'Cold food', 'lines' => [['bill_line_id' => $kottu, 'quantity' => $qty]]]);

    $amounts = [];
    $amounts[] = $refund(1)->assertCreated()->json('data.refund.amount');
    $amounts[] = $refund(1)->assertCreated()->json('data.refund.amount');
    $refund(2)->assertStatus(422)->assertJsonPath('error.code', 'refund_quantity_exceeded'); // 2 + 2 > 3
    $last = $refund(1)->assertCreated()->json('data');
    $amounts[] = $last['refund']['amount'];
    $refund(1)->assertStatus(422)->assertJsonPath('error.code', 'refund_quantity_exceeded');

    expect($last['order_status'])->toBe('partially_refunded')
        ->and(bcadd(bcadd($amounts[0], $amounts[1], 2), $amounts[2], 2))->toBe($bill['lines'][0]['total_amount'])
        ->and($last['refunded_total'])->toBe($bill['lines'][0]['total_amount']);
    $qty = ($this->in)(fn () => DB::connection('tenant')->table('refund_lines')->where('bill_line_id', $kottu)->sum('quantity'));
    expect((float) $qty)->toBe(3.0);
});

it('restores the bill balance when a payment is voided', function () {
    [$o, $bill] = ($this->billed)(['order_type' => 'dine_in', 'table_id' => $this->ids['T2'], 'lines' => [($this->kottuLine)()]]);
    $pay = ($this->req)('cashier', 'POST', "{$this->b}/bills/{$bill['id']}/payments", ['version' => $o['version'] + 1,
        'payments' => [['method' => 'card', 'amount' => '1000.00', 'reference' => '4821']]])->assertCreated()->json('data');
    expect($pay['bill']['balance_due'])->toBe(bcsub($bill['grand_total'], '1000', 2))->and($pay['order_status'])->toBe('billed');

    ($this->req)('manager', 'POST', "{$this->b}/payments/{$pay['payments'][0]['id']}/void", ['reason' => 'Wrong card'])->assertOk()
        ->assertJsonPath('data.payment.status', 'void')
        ->assertJsonPath('data.bill.paid_total', '0.00')
        ->assertJsonPath('data.bill.balance_due', $bill['grand_total'])
        ->assertJsonPath('data.bill.status', 'issued');
    ($this->req)('manager', 'POST', "{$this->b}/payments/{$pay['payments'][0]['id']}/void", ['reason' => 'Again'])
        ->assertStatus(422)->assertJsonPath('error.code', 'payment_already_void');

    $order = ($this->order)($o['id']);
    expect($order['paid_total'])->toBe('0.00')->and($order['status'])->toBe('billed');
    // A voided payment no longer blocks reopening, and the full amount can be taken again.
    ($this->req)('cashier', 'POST', "{$this->b}/bills/{$bill['id']}/payments", ['version' => $order['version'],
        'payments' => [['method' => 'cash', 'amount' => $bill['grand_total']]]])->assertCreated()->assertJsonPath('data.order_status', 'paid');
});

it('voids the bill on reopen and issues a fresh one on re-bill', function () {
    [$o, $bill] = ($this->billed)(['order_type' => 'dine_in', 'table_id' => $this->ids['T3'], 'lines' => [($this->teaLine)()]]);
    $r = ($this->req)('manager', 'POST', "{$this->b}/orders/{$o['id']}/reopen", ['version' => $o['version'] + 1, 'reason' => 'Added dessert'])
        ->assertOk()->assertJsonPath('data.status', 'open')->json('data');
    ($this->req)('owner', 'GET', "{$this->b}/bills/{$bill['id']}")->assertOk()->assertJsonPath('data.status', 'void');
    ($this->req)('cashier', 'POST', "{$this->b}/bills/{$bill['id']}/payments", ['version' => $r['version'], 'payments' => [['method' => 'cash', 'amount' => '1']]])
        ->assertStatus(422)->assertJsonPath('error.code', 'bill_not_payable');
    ($this->req)('cashier', 'POST', "{$this->b}/bills/{$bill['id']}/receipt/printed")->assertStatus(422)->assertJsonPath('error.code', 'bill_void');
    // Table stays occupied while the order is open again.
    expect(($this->in)(fn () => DB::connection('tenant')->table('dining_tables')->where('id', $this->ids['T3'])->value('status')))->toBe('occupied');

    $r = ($this->req)('cashier', 'POST', "{$this->b}/orders/{$o['id']}/lines", ['version' => $r['version'], 'lines' => [($this->teaLine)()]])->assertCreated()->json('data');
    $new = ($this->req)('cashier', 'POST', "{$this->b}/orders/{$o['id']}/bill", ['version' => $r['version']])->assertCreated()->json('data');
    expect($new['id'])->not->toBe($bill['id'])->and($new['bill_number'])->not->toBe($bill['bill_number'])->and($new['status'])->toBe('issued');
    expect(($this->in)(fn () => DB::connection('tenant')->table('bills')->where('order_id', $o['id'])->pluck('status')->sort()->values()->all()))
        ->toBe(['issued', 'void']);
});

it('counts receipt prints and needs receipts.reprint for a reprint', function () {
    [, $bill] = ($this->billed)(['order_type' => 'takeaway', 'lines' => [($this->teaLine)()]]);
    $u = "{$this->b}/bills/{$bill['id']}/receipt";
    expect($bill['print_count'])->toBe(0);
    ($this->req)('cashier', 'GET', $u)->assertOk()->assertJsonPath('data.bill.is_copy', false);
    ($this->req)('cashier', 'POST', "$u/printed")->assertOk()->assertJsonPath('data.print_count', 1);
    ($this->req)('cashier', 'POST', "$u/printed")->assertForbidden();
    ($this->req)('kitchen', 'POST', "$u/printed")->assertForbidden();
    ($this->req)('cashier', 'GET', $u)->assertOk()->assertJsonPath('data.bill.is_copy', true);
    ($this->req)('manager', 'POST', "$u/printed")->assertOk()->assertJsonPath('data.print_count', 2);
    ($this->req)('owner', 'GET', "{$this->b}/bills/{$bill['id']}")->assertJsonPath('data.print_count', 2);
    expect(($this->audits)('receipt_printed'))->toBe(1)->and(($this->audits)('receipt_reprinted'))->toBe(1);
});

it('404s a Kandy manager on every MAIN order and bill route under Kandy, 403 under MAIN (spec 6.6)', function () {
    [$o, $bill] = ($this->billed)(['order_type' => 'takeaway', 'lines' => [($this->teaLine)()]]);
    $open = ($this->req)('cashier', 'POST', "{$this->b}/orders", ['order_type' => 'takeaway', 'lines' => [($this->teaLine)()]])->json('data');
    $line = $open['lines'][0]['id'];
    $pay = ($this->req)('cashier', 'POST', "{$this->b}/bills/{$bill['id']}/payments", ['version' => $o['version'] + 1,
        'payments' => [['method' => 'card', 'amount' => '1.00', 'reference' => '1111']]])->json('data.payments.0.id');
    $routes = [
        ['GET', "/orders/{$o['id']}", []], ['GET', "/bills/{$bill['id']}", []], ['GET', "/bills/{$bill['id']}/receipt", []],
        ['GET', "/orders/{$o['id']}/refunds", []],
        ['PATCH', "/orders/{$open['id']}", ['version' => $open['version'], 'note' => 'x']],
        ['POST', "/orders/{$open['id']}/lines", ['version' => $open['version'], 'lines' => [($this->teaLine)()]]],
        ['POST', "/orders/{$open['id']}/lines/$line/void", ['version' => $open['version'], 'reason' => 'Nope']],
        ['PUT', "/orders/{$open['id']}/discount", ['version' => $open['version'], 'type' => null]],
        ['PUT', "/orders/{$open['id']}/lines/$line/discount", ['version' => $open['version'], 'type' => null]],
        ['POST', "/orders/{$open['id']}/cancel", ['version' => $open['version'], 'reason' => 'Nope']],
        ['POST', "/orders/{$open['id']}/bill", ['version' => $open['version']]],
        ['POST', "/orders/{$o['id']}/reopen", ['version' => 1, 'reason' => 'Nope']],
        ['POST', "/bills/{$bill['id']}/payments", ['version' => 1, 'payments' => [['method' => 'cash', 'amount' => '1']]]],
        ['POST', "/payments/$pay/void", ['reason' => 'Nope']],
        ['POST', "/orders/{$o['id']}/refunds", ['method' => 'cash', 'reason' => 'Nope', 'amount' => '1']],
        ['POST', "/bills/{$bill['id']}/receipt/printed", []],
    ];
    $before = ($this->auditCount)();
    foreach ($routes as [$m, $u, $body]) {
        expect(($this->req)('kandy.manager', $m, $this->k.$u, $body)->status())->toBe(404, "$m Kandy$u");
        expect(($this->req)('kandy.manager', $m, $this->b.$u, $body)->status())->toBe(403, "$m MAIN$u");
    }
    expect(($this->auditCount)())->toBe($before);
    expect(($this->order)($open['id']))->toMatchArray(['status' => 'open', 'version' => $open['version'], 'note' => null]);
});

it('gives kitchen 403 on every POS write route and changes nothing (spec 6.5)', function () {
    [$o, $bill] = ($this->billed)(['order_type' => 'takeaway', 'lines' => [($this->teaLine)()]]);
    $open = ($this->req)('cashier', 'POST', "{$this->b}/orders", ['order_type' => 'takeaway', 'lines' => [($this->teaLine)()]])->json('data');
    $line = $open['lines'][0]['id'];
    $pay = ($this->req)('cashier', 'POST', "{$this->b}/bills/{$bill['id']}/payments", ['version' => $o['version'] + 1,
        'payments' => [['method' => 'card', 'amount' => '1.00', 'reference' => '1111']]])->json('data.payments.0.id');
    ($this->req)('cashier', 'POST', "{$this->b}/bills/{$bill['id']}/receipt/printed")->assertOk();
    $v = $open['version'];
    $writes = [
        ['POST', '/orders', ['order_type' => 'takeaway']],
        ['PATCH', "/orders/{$open['id']}", ['version' => $v, 'note' => 'x']],
        ['POST', "/orders/{$open['id']}/lines", ['version' => $v, 'lines' => [($this->teaLine)()]]],
        ['POST', "/orders/{$open['id']}/lines/$line/void", ['version' => $v, 'reason' => 'Nope']],
        ['PUT', "/orders/{$open['id']}/discount", ['version' => $v, 'type' => 'percent', 'value' => '5', 'reason' => 'Nope']],
        ['PUT', "/orders/{$open['id']}/lines/$line/discount", ['version' => $v, 'type' => 'percent', 'value' => '5', 'reason' => 'Nope']],
        ['POST', "/orders/{$open['id']}/cancel", ['version' => $v, 'reason' => 'Nope']],
        ['POST', "/orders/{$open['id']}/bill", ['version' => $v]],
        ['POST', "/orders/{$o['id']}/reopen", ['version' => 1, 'reason' => 'Nope']],
        ['POST', "/bills/{$bill['id']}/payments", ['version' => 1, 'payments' => [['method' => 'cash', 'amount' => '1']]]],
        ['POST', "/payments/$pay/void", ['reason' => 'Nope']],
        ['POST', "/orders/{$o['id']}/refunds", ['method' => 'cash', 'reason' => 'Nope', 'amount' => '1']],
        ['POST', "/bills/{$bill['id']}/receipt/printed", []], // a reprint, needs receipts.reprint
    ];
    $before = ($this->auditCount)();
    foreach ($writes as [$m, $u, $body]) {
        expect(($this->req)('kitchen', $m, $this->b.$u, $body)->status())->toBe(403, "$m $u");
    }
    expect(($this->auditCount)())->toBe($before);
});

it('writes an audit row for every POS write route (spec 6.10)', function () {
    $step = function (string $action, string $who, string $m, string $u, array $body = [], int $status = 200) {
        $before = ($this->audits)($action);
        $res = ($this->req)($who, $m, $this->b.$u, $body);
        expect($res->status())->toBe($status, "$m $u: ".$res->getContent());
        expect(($this->audits)($action))->toBeGreaterThan($before, "no '$action' audit for $m $u");

        return $res->json('data');
    };
    $o = $step('created', 'cashier', 'POST', '/orders', ['order_type' => 'dine_in', 'table_id' => $this->ids['T1']], 201);
    $o = $step('updated', 'cashier', 'PATCH', "/orders/{$o['id']}", ['version' => $o['version'], 'guest_count' => 3]);
    $o = $step('line_added', 'cashier', 'POST', "/orders/{$o['id']}/lines", ['version' => $o['version'], 'lines' => [($this->kottuLine)(), ($this->teaLine)()]], 201);
    $o = $step('line_voided', 'cashier', 'POST', "/orders/{$o['id']}/lines/{$o['lines'][1]['id']}/void", ['version' => $o['version'], 'reason' => 'Changed mind']);
    $o = $step('line_discount_changed', 'cashier', 'PUT', "/orders/{$o['id']}/lines/{$o['lines'][0]['id']}/discount", ['version' => $o['version'], 'type' => 'percent', 'value' => '5', 'reason' => 'Regular']);
    $before = ($this->auditCount)();
    $o = ($this->req)('cashier', 'PUT', "{$this->b}/orders/{$o['id']}/discount", ['version' => $o['version'], 'type' => 'fixed', 'value' => '50', 'reason' => 'Regular'])->assertOk()->json('data');
    expect(($this->auditCount)())->toBeGreaterThan($before, 'order discount');
    $bill = $step('billed', 'cashier', 'POST', "/orders/{$o['id']}/bill", ['version' => $o['version']], 201);
    $o = $step('reopened', 'manager', 'POST', "/orders/{$o['id']}/reopen", ['version' => $o['version'] + 1, 'reason' => 'Added dessert']);
    $bill = $step('billed', 'cashier', 'POST', "/orders/{$o['id']}/bill", ['version' => $o['version']], 201);
    $o = ($this->order)($o['id']);
    $pay = $step('payment_applied', 'cashier', 'POST', "/bills/{$bill['id']}/payments", ['version' => $o['version'], 'payments' => [['method' => 'card', 'amount' => '100.00', 'reference' => '4821']]], 201);
    $step('voided', 'manager', 'POST', "/payments/{$pay['payments'][0]['id']}/void", ['reason' => 'Wrong card']);
    $o = ($this->order)($o['id']);
    $step('paid', 'cashier', 'POST', "/bills/{$bill['id']}/payments", ['version' => $o['version'], 'payments' => [['method' => 'cash', 'amount' => $bill['grand_total']]]], 201);
    $step('receipt_printed', 'cashier', 'POST', "/bills/{$bill['id']}/receipt/printed");
    $step('receipt_reprinted', 'manager', 'POST', "/bills/{$bill['id']}/receipt/printed");
    $before = ($this->auditCount)();
    ($this->req)('manager', 'POST', "{$this->b}/orders/{$o['id']}/refunds", ['method' => 'cash', 'reason' => 'Cold food', 'amount' => '10'])->assertCreated();
    expect(($this->auditCount)())->toBeGreaterThan($before, 'refund');

    $c = ($this->req)('cashier', 'POST', "{$this->b}/orders", ['order_type' => 'takeaway'])->json('data');
    $step('cancelled', 'manager', 'POST', "/orders/{$c['id']}/cancel", ['version' => $c['version'], 'reason' => 'Walked out']);
});
