<?php

use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../M4/Setup.php';

/** M10c c2 (docs/m10c-spec.md §c2): split by item and by seat; parts sum exactly to the bill. */
beforeEach(function () {
    m4Setup($this);
    $this->o = "/branches/{$this->main->id}/orders";
    $this->bills = "/branches/{$this->main->id}/bills";
    ($this->linkTax)($this->ids['kottuItem'], $this->ids['sc']);
    ($this->linkTax)($this->ids['teaItem'], $this->ids['sc']);
    $this->order = fn (array $body) => ($this->req)('cashier', 'POST', $this->o, $body)->assertCreated()->json('data');
    $this->bill = function (array $o) {
        $b = ($this->req)('cashier', 'POST', "{$this->o}/{$o['id']}/bill", ['version' => $o['version']])->assertCreated()->json('data');

        return [$b, $o['version'] + 1];
    };
    $this->split = fn (string $bill, int $version, array $body) => ($this->req)('cashier', 'POST', "{$this->bills}/{$bill}/split", ['version' => $version] + $body);
    $this->pay = fn (string $bill, int $version, ?string $split, string $amount) => ($this->req)('cashier', 'POST', "{$this->bills}/{$bill}/payments",
        ['version' => $version, 'split_id' => $split, 'payments' => [['method' => 'cash', 'amount' => $amount]]]);
    $this->sums = function (array $b) {
        foreach (['subtotal', 'discount_total', 'service_charge_total', 'tax_total', 'delivery_fee', 'grand_total'] as $c) {
            $sum = array_reduce($b['splits'], fn ($s, $p) => $s->plus($p[$c]), BigDecimal::zero());
            expect((string) $sum->toScale(2))->toBe($b[$c], "{$c} of the parts");
        }
    };
});

it('splits by item, including a shared item, a delivery fee and rounding, and pays each part', function () {
    $o = ($this->order)(['order_type' => 'delivery', 'customer_name' => 'Nimal', 'customer_phone' => '0771234567',
        'delivery_address' => '12 Galle Road', 'delivery_fee' => '100.01', 'lines' => [($this->kottuLine)(1), ($this->teaLine)(2)]]);
    [$b, $v] = ($this->bill)($o);
    [$kottu, $tea] = array_column($b['lines'], 'id');
    $s = ($this->split)($b['id'], $v, ['mode' => 'item', 'parts' => [
        ['label' => 'Amal', 'lines' => [['bill_line_id' => $kottu, 'quantity' => '0.333'], ['bill_line_id' => $tea, 'quantity' => 1]]],
        ['lines' => [['bill_line_id' => $kottu, 'quantity' => '0.333'], ['bill_line_id' => $tea, 'quantity' => 1]]],
        ['lines' => [['bill_line_id' => $kottu, 'quantity' => '0.334']]],
    ]])->assertCreated()->json('data');
    $v++;
    expect($s['splits'])->toHaveCount(3)->and($s['splits'][0]['label'])->toBe('Amal')->and($s['splits'][1]['label'])->toBe('Part 2')
        ->and($s['grand_total'])->toBe($b['grand_total']);
    ($this->sums)($s);

    ($this->pay)($b['id'], $v, null, '1.00')->assertStatus(422)->assertJsonPath('error.code', 'split_required');
    $over = (string) BigDecimal::of($s['splits'][0]['balance_due'])->plus('0.01');
    ($this->pay)($b['id'], $v, $s['splits'][0]['id'], $over)->assertStatus(422)->assertJsonPath('error.code', 'payment_exceeds_balance');
    foreach ($s['splits'] as $k => $part) {
        $r = ($this->pay)($b['id'], $v, $part['id'], $part['grand_total'])->assertCreated();
        $v++;
        expect($r->json('data.bill.splits')[$k]['status'])->toBe('paid')
            ->and($r->json('data.payments.0.bill_split_id'))->toBe($part['id'])
            ->and($r->json('data.order_status'))->toBe($k === 2 ? 'paid' : 'billed');
    }
    ($this->pay)($b['id'], $v, $s['splits'][0]['id'], '1.00')->assertStatus(422);
});

it('splits by seat and shares unseated lines evenly between the seats', function () {
    $o = ($this->order)(['order_type' => 'dine_in', 'table_id' => $this->ids['T2'], 'lines' => [
        ['seat_no' => 1] + ($this->kottuLine)(1), ['seat_no' => 2] + ($this->teaLine)(1), ['seat_no' => 3] + ($this->teaLine)(2), ($this->teaLine)(1),
    ]]);
    [$b, $v] = ($this->bill)($o);
    $s = ($this->split)($b['id'], $v, ['mode' => 'seat'])->assertCreated()->json('data');
    expect(array_column($s['splits'], 'label'))->toBe(['Seat 1', 'Seat 2', 'Seat 3'])->and(array_column($s['splits'], 'seat_no'))->toBe([1, 2, 3]);
    ($this->sums)($s);
    $shared = end($b['lines'])['id'];
    $shares = collect($s['splits'])->map(fn ($p) => collect($p['lines'])->firstWhere('bill_line_id', $shared)['quantity'])->all();
    expect($shares)->toBe(['0.333', '0.333', '0.334']);
});

it('refuses seat split without two seats, incomplete item splits and stale versions', function () {
    $o = ($this->order)(['order_type' => 'takeaway', 'lines' => [($this->kottuLine)(1), ($this->teaLine)(2)]]);
    [$b, $v] = ($this->bill)($o);
    [$kottu, $tea] = array_column($b['lines'], 'id');
    ($this->split)($b['id'], $v, ['mode' => 'seat'])->assertStatus(422)->assertJsonPath('error.code', 'split_needs_seats');
    ($this->split)($b['id'], $v, ['mode' => 'item', 'parts' => [['lines' => [['bill_line_id' => $kottu, 'quantity' => 1]]],
        ['lines' => [['bill_line_id' => $tea, 'quantity' => 1]]]]])->assertStatus(422)->assertJsonPath('error.code', 'split_lines_mismatch');
    ($this->split)($b['id'], $v, ['mode' => 'item', 'parts' => [['lines' => [['bill_line_id' => $kottu, 'quantity' => 1], ['bill_line_id' => $tea, 'quantity' => 2]]]]])
        ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    $parts = ['mode' => 'item', 'parts' => [['lines' => [['bill_line_id' => $kottu, 'quantity' => 1]]], ['lines' => [['bill_line_id' => $tea, 'quantity' => 2]]]]];
    ($this->split)($b['id'], $v - 1, $parts)->assertStatus(409);
    ($this->split)($b['id'], $v, $parts)->assertCreated();
    ($this->split)($b['id'], $v + 1, $parts)->assertStatus(409)->assertJsonPath('error.code', 'bill_already_split');
});

it('undoes a split only without payments, and reopening the bill voids its parts', function () {
    $o = ($this->order)(['order_type' => 'takeaway', 'lines' => [($this->kottuLine)(1), ($this->teaLine)(2)]]);
    [$b, $v] = ($this->bill)($o);
    [$kottu, $tea] = array_column($b['lines'], 'id');
    $parts = ['mode' => 'item', 'parts' => [['lines' => [['bill_line_id' => $kottu, 'quantity' => 1]]], ['lines' => [['bill_line_id' => $tea, 'quantity' => 2]]]]];
    $s = ($this->split)($b['id'], $v++, $parts)->assertCreated()->json('data');
    ($this->pay)($b['id'], $v++, $s['splits'][1]['id'], $s['splits'][1]['grand_total'])->assertCreated();
    ($this->req)('cashier', 'DELETE', "{$this->bills}/{$b['id']}/split", ['version' => $v])->assertStatus(409)->assertJsonPath('error.code', 'split_has_payments');

    $o2 = ($this->order)(['order_type' => 'takeaway', 'lines' => [($this->kottuLine)(1), ($this->teaLine)(2)]]);
    [$b2, $v2] = ($this->bill)($o2);
    [$k2, $t2] = array_column($b2['lines'], 'id');
    $p2 = ['mode' => 'item', 'parts' => [['lines' => [['bill_line_id' => $k2, 'quantity' => 1]]], ['lines' => [['bill_line_id' => $t2, 'quantity' => 2]]]]];
    ($this->split)($b2['id'], $v2++, $p2)->assertCreated();
    ($this->req)('cashier', 'DELETE', "{$this->bills}/{$b2['id']}/split", ['version' => $v2++])->assertOk()->assertJsonPath('data.splits', []);
    ($this->split)($b2['id'], $v2++, $p2)->assertCreated()->assertJsonCount(2, 'data.splits');
    ($this->req)('manager', 'POST', "{$this->o}/{$o2['id']}/reopen", ['version' => $v2, 'reason' => 'Wrong items'])->assertOk();
    expect(($this->in)(fn () => DB::connection('tenant')->table('bill_splits')->where('bill_id', $b2['id'])->where('status', '!=', 'void')->count()))->toBe(0);
});

it('sets a line seat on an open order only, with the version', function () {
    $o = ($this->order)(['order_type' => 'dine_in', 'table_id' => $this->ids['T2'], 'lines' => [($this->teaLine)(1)]]);
    $line = $o['lines'][0]['id'];
    $u = "{$this->o}/{$o['id']}/lines/{$line}/seat";
    ($this->req)('cashier', 'PATCH', $u, ['version' => $o['version'], 'seat_no' => 100])->assertStatus(422);
    $r = ($this->req)('cashier', 'PATCH', $u, ['version' => $o['version'], 'seat_no' => 4])->assertOk()->assertJsonPath('data.lines.0.seat_no', 4)->json('data');
    ($this->req)('cashier', 'PATCH', $u, ['version' => $o['version'], 'seat_no' => 2])->assertStatus(409);
    [, $v] = ($this->bill)($r);
    ($this->req)('cashier', 'PATCH', $u, ['version' => $v, 'seat_no' => null])->assertStatus(422)->assertJsonPath('error.code', 'order_not_open');
});
