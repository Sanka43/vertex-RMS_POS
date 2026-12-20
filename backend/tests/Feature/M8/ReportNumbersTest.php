<?php

use App\Modules\Reports\Csv;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Setup.php';

/**
 * docs/m8-spec.md decisions 5–6 and "Report numbers": a fixed set of orders built through the POS API at fixed
 * times, with the expected figures summed straight from the bills / payments / refunds rows.
 */
beforeEach(function () {
    m8Setup($this);
    // Inclusive tax on tea, so tax_inclusive_total is non-zero (VAT + service charge are exclusive in the demo).
    $incl = ($this->in)(fn () => $this->main->taxProfiles()->create(['tax_name' => 'SSCL', 'rate' => 2.5, 'tax_type' => 'tax', 'is_inclusive' => true])->id);
    ($this->linkTax)($this->ids['teaItem'], $incl);
    ($this->linkTax)($this->ids['kottuItem'], $this->ids['sc']);
    // Fixed times a few days ahead (going back before the subscription start would lock the tenant).
    $base = CarbonImmutable::now('UTC')->addDays(3)->startOfDay();
    $at = function (int $day, string $hm) use ($base) {
        $this->travelTo($base->addDays($day)->setTimeFromTimeString($hm));
        $this->tokens = []; // tokens expire across the jump: sign in again
    };
    $this->D1 = $base->toDateString();
    $this->D2 = $base->addDay()->toDateString();
    $this->D3 = $base->addDays(2)->toDateString();

    // Day 1, 09:30 Colombo.
    $at(0, '04:00');
    // A: dine-in with service charge, 10% order discount, split cash + card.
    $a = ($this->req)('cashier', 'POST', "{$this->b}/orders", ['order_type' => 'dine_in', 'table_id' => $this->ids['T1'],
        'lines' => [($this->kottuLine)(2), ($this->teaLine)(1)]])->assertCreated()->json('data');
    ($this->req)('cashier', 'PUT', "{$this->b}/orders/{$a['id']}/discount", ['version' => $a['version'], 'type' => 'percent', 'value' => '10', 'reason' => 'Regular'])->assertOk();
    $billA = ($this->req)('cashier', 'POST', "{$this->b}/orders/{$a['id']}/bill", ['version' => ($this->version)($a['id'])])->assertCreated()->json('data');
    $half = bcdiv($billA['grand_total'], '2', 2);
    ($this->pay)($a['id'], $billA['id'], [['cash', $half], ['card', bcsub($billA['grand_total'], $half, 2)]]);
    $this->A = [$a, $billA];

    // B: takeaway, tea line voided before billing.
    $b = ($this->req)('cashier', 'POST', "{$this->b}/orders", ['order_type' => 'takeaway', 'lines' => [($this->kottuLine)(1), ($this->teaLine)(1)]])->assertCreated()->json('data');
    ($this->req)('manager', 'POST', "{$this->b}/orders/{$b['id']}/lines/{$b['lines'][1]['id']}/void", ['version' => $b['version'], 'reason' => 'Wrong item'])->assertOk();
    $billB = ($this->req)('cashier', 'POST', "{$this->b}/orders/{$b['id']}/bill", ['version' => ($this->version)($b['id'])])->assertCreated()->json('data');
    ($this->pay)($b['id'], $billB['id'], [['cash', $billB['grand_total']]]);

    // C: a card payment voided, then paid in cash.
    [$c, $billC] = ($this->billed)(['order_type' => 'takeaway', 'lines' => [($this->teaLine)(2)]]);
    $p = ($this->pay)($c['id'], $billC['id'], [['card', '10.00']]);
    ($this->req)('manager', 'POST', "{$this->b}/payments/{$p['payments'][0]['id']}/void", ['reason' => 'Wrong card'])->assertOk();
    ($this->pay)($c['id'], $billC['id'], [['cash', $billC['grand_total']]]);

    // D: cancelled. E: billed but never paid (excluded everywhere).
    $d = ($this->req)('cashier', 'POST', "{$this->b}/orders", ['order_type' => 'takeaway', 'lines' => [($this->teaLine)(1)]])->assertCreated()->json('data');
    ($this->req)('manager', 'POST', "{$this->b}/orders/{$d['id']}/cancel", ['version' => $d['version'], 'reason' => 'Customer left'])->assertOk();
    ($this->billed)(['order_type' => 'takeaway', 'lines' => [($this->kottuLine)(3)]]);

    // Day 2, 10:30 Colombo: partial refund of order A (one kottu).
    $at(1, '05:00');
    $this->refundA = ($this->refund)($a['id'], [['bill_line_id' => $billA['lines'][0]['id'], 'quantity' => 1]])['refund'];

    // Timezone boundary: F at 23:30 on day 2, G at 00:30 on day 3 (Colombo).
    $at(1, '18:00');
    $this->F = ($this->paid)([($this->teaLine)(1)]);
    $at(1, '19:00');
    $this->G = ($this->paid)([($this->teaLine)(1)]);
    $at(2, '06:00');

    $this->bills = fn (string $date) => ($this->in)(fn () => DB::connection('tenant')->table('bills as b')->join('orders as o', 'o.id', '=', 'b.order_id')
        ->where('o.business_date', $date)->whereIn('o.status', ['paid', 'partially_refunded', 'refunded'])->where('b.status', '<>', 'void')
        ->get(['b.subtotal', 'b.discount_total', 'b.service_charge_total', 'b.tax_total', 'b.tax_inclusive_total', 'b.grand_total']));
    $this->sum = fn ($rows, string $col) => array_reduce($rows->all(), fn ($c, $r) => bcadd($c, (string) $r->{$col}, 2), '0.00');
});

it('computes the sales summary from bills by business date, with refunds on the refund day', function () {
    $res = ($this->report)('owner', 'sales-summary', ['from' => $this->D1, 'to' => $this->D3, 'branch_ids' => [$this->main->id]])->assertOk();
    $rows = collect($res->json('data.rows'))->keyBy('period');
    $d1 = $rows[$this->D1];
    $bills = ($this->bills)($this->D1);
    $s = fn ($c) => ($this->sum)($bills, $c);

    expect($bills)->toHaveCount(3)
        ->and($d1['orders'])->toBe(3)
        ->and($d1['gross'])->toBe($s('subtotal'))
        ->and($d1['discounts'])->toBe($s('discount_total'))
        ->and($d1['service_charge'])->toBe($s('service_charge_total'))
        ->and($d1['tax_exclusive'])->toBe($s('tax_total'))
        ->and($d1['tax_inclusive'])->toBe($s('tax_inclusive_total'))
        ->and($d1['total_billed'])->toBe($s('grand_total'))
        ->and(bccomp($d1['discounts'], '0', 2))->toBe(1)
        ->and(bccomp($d1['service_charge'], '0', 2))->toBe(1)
        ->and(bccomp($d1['tax_inclusive'], '0', 2))->toBe(1)
        ->and($d1['refunds'])->toBe('0.00');

    // Definitions: net = gross − discounts − inclusive tax; total = gross − discounts + service charge + exclusive tax.
    expect($d1['net_sales'])->toBe(bcsub(bcsub($d1['gross'], $d1['discounts'], 2), $d1['tax_inclusive'], 2))
        ->and($d1['total_billed'])->toBe(bcadd(bcadd(bcsub($d1['gross'], $d1['discounts'], 2), $d1['service_charge'], 2), $d1['tax_exclusive'], 2))
        ->and($d1['average_bill'])->toBe(bcdiv(bcadd($d1['total_billed'], '0.005', 3), '3', 2));

    // Refund lands on day 2 only; F is day 2, G is day 3 (23:30 / 00:30 Colombo).
    expect($rows[$this->D2]['refunds'])->toBe($this->refundA['amount'])
        ->and($rows[$this->D2]['orders'])->toBe(1)
        ->and($rows[$this->D3]['orders'])->toBe(1)
        ->and($rows[$this->D2]['net_after_refunds'])->toBe(bcsub($rows[$this->D2]['total_billed'], $this->refundA['amount'], 2));

    // Day rows add up to the totals row.
    $totals = $res->json('data.totals');
    foreach (['gross', 'discounts', 'net_sales', 'service_charge', 'tax_exclusive', 'tax_inclusive', 'total_billed', 'refunds'] as $k) {
        expect($totals[$k])->toBe($rows->reduce(fn ($c, $r) => bcadd($c, $r[$k], 2), '0.00'));
    }
    expect($totals['orders'])->toBe(5)
        ->and($res->json('meta.timezone'))->toBe('Asia/Colombo')
        ->and($res->json('meta.definition'))->toContain('inclusive tax');
});

it('reconciles payments − refunds with the sales summary and lists the voided payment separately', function () {
    $q = ['from' => $this->D1, 'to' => $this->D3];
    $pay = ($this->report)('owner', 'payments', $q)->assertOk();
    $sales = ($this->report)('owner', 'sales-summary', $q)->json('data.totals');
    $t = $pay->json('data.totals');

    // Every paid order was paid in full and the voided card payment is excluded, so collections = total billed.
    expect($t['payments'])->toBe($sales['total_billed'])
        ->and($t['refunds'])->toBe($sales['refunds'])
        ->and($t['net_collected'])->toBe(bcsub($sales['total_billed'], $sales['refunds'], 2))
        ->and($t['by_method'])->toHaveKeys(['cash', 'card'])
        ->and($pay->json('data.voided'))->toHaveCount(1)
        ->and($pay->json('data.voided.0.amount'))->toBe('10.00')
        ->and($pay->json('data.voided.0.reason'))->toBe('Wrong card');

    // F (23:30) counts on day 2 and G (00:30) on day 3 by local received date.
    $days = collect($pay->json('data.rows'))->groupBy('date')->map(fn ($r) => $r->sum('payment_count'));
    expect($days[$this->D2])->toBe(1)->and($days[$this->D3])->toBe(1);
});

it('splits tax by profile and matches the bill tax columns', function () {
    $rows = collect(($this->report)('owner', 'tax', ['from' => $this->D1, 'to' => $this->D1])->assertOk()->json('data.rows'));
    $bills = ($this->bills)($this->D1);
    $sum = fn ($incl) => $rows->where('is_inclusive', $incl)->reduce(fn ($c, $r) => bcadd($c, $r['tax_amount'], 2), '0.00');

    expect($rows->pluck('tax_name')->unique()->sort()->values()->all())->toBe(['SSCL', 'VAT'])
        ->and($sum(true))->toBe(($this->sum)($bills, 'tax_inclusive_total'))
        ->and($sum(false))->toBe(($this->sum)($bills, 'tax_total'));
});

it('lists voided lines, voided payments, cancelled orders and refunds with the restocked flag', function () {
    $rows = collect(($this->report)('owner', 'voids-refunds', ['from' => $this->D1, 'to' => $this->D3])->assertOk()->json('data.rows'));
    $by = $rows->groupBy('section');

    expect($by->keys()->sort()->values()->all())->toBe(['cancelled_order', 'refund', 'voided_line', 'voided_payment'])
        ->and($by['voided_line'][0]['reason'])->toBe('Wrong item')
        ->and($by['voided_line'][0]['user_name'])->toBe('Kamal Perera')
        ->and($by['cancelled_order'][0]['reason'])->toBe('Customer left')
        ->and($by['refund'][0]['amount'])->toBe($this->refundA['amount'])
        ->and($by['refund'][0]['restocked'])->toBeFalse()
        ->and($by['voided_line'][0]['restocked'])->toBeNull();

    // Filter by user: only the manager's actions.
    $cashierId = ($this->in)(fn () => DB::connection('tenant')->table('users')->where('email', "cashier@{$this->tenant->slug}.test")->value('id'));
    expect(($this->report)('owner', 'voids-refunds', ['from' => $this->D1, 'to' => $this->D3, 'user_id' => $cashierId])->json('data.rows'))->toBe([]);
});

it('rolls items and categories up to the same gross and discounts as the summary', function () {
    $q = ['from' => $this->D1, 'to' => $this->D1];
    $items = collect(($this->report)('owner', 'sales-by-item', $q)->assertOk()->json('data.rows'));
    $cats = collect(($this->report)('owner', 'sales-by-category', $q)->assertOk()->json('data.rows'));
    $sum = ($this->report)('owner', 'sales-summary', $q)->json('data.totals');
    $add = fn ($rows, $k) => $rows->reduce(fn ($c, $r) => bcadd($c, $r[$k], 2), '0.00');

    expect($add($items, 'gross'))->toBe($sum['gross'])
        ->and($add($items, 'discounts'))->toBe($sum['discounts'])
        ->and($add($cats, 'gross'))->toBe($sum['gross'])
        ->and($add($items, 'net'))->toBe(bcsub($sum['gross'], $sum['discounts'], 2));
    $tea = $items->firstWhere('item_variant_id', $this->ids['tea']);
    expect($tea['quantity'])->toBe('3.000')->and($tea['void_quantity'])->toBe('1.000');
    expect(($this->report)('owner', 'sales-by-item', $q + ['top' => 1])->json('data.rows'))->toHaveCount(1);
});

it('reports hours, cashiers and CSV with BOM, filter header and formula-safe cells', function () {
    $q = ['from' => $this->D1, 'to' => $this->D1];
    $hours = collect(($this->report)('owner', 'sales-by-hour', $q)->assertOk()->json('data.rows'));
    expect($hours->sum('orders'))->toBe(3)->and($hours->first()['hour'])->toBe(9);

    $cash = collect(($this->report)('owner', 'cashiers', $q)->assertOk()->json('data.rows'))->keyBy('user_name');
    expect($cash['Nimali Silva']['orders'])->toBe(3)->and($cash['Kamal Perera']['void_lines'])->toBe(1);

    $csv = ($this->report)('owner', 'voids-refunds', ['from' => $this->D1, 'to' => $this->D3, 'format' => 'csv'])->assertOk();
    $body = $csv->getContent();
    expect($csv->headers->get('Content-Type'))->toContain('text/csv')
        ->and(str_starts_with($body, "\u{FEFF}\"Filters\""))->toBeTrue()
        ->and($body)->toContain("\"from {$this->D1}\"")->and($body)->toContain('"section"');
    expect(Csv::cell('=HYPERLINK("x")'))->toBe('"\'=HYPERLINK(""x"")"')
        ->and(Csv::cell('-12.50'))->toBe('"-12.50"');
});
