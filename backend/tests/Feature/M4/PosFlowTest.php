<?php

use App\Modules\Business\TaxProfile;
use App\Modules\Pos\Order;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Setup.php';

beforeEach(fn () => m4Setup($this));

it('runs a dine-in order from table to split payment (spec 6.1)', function () {
    $b = "/branches/{$this->main->id}";
    $o = ($this->req)('cashier', 'POST', "$b/orders", ['order_type' => 'dine_in', 'table_id' => $this->ids['T1'], 'guest_count' => 2,
        'lines' => [($this->kottuLine)()]])->assertCreated()->json('data');
    expect($o['status'])->toBe('open')->and($o['order_number'])->toMatch('/^\d{8}-0001$/')
        ->and($o['lines'][0]['line_subtotal'])->toBe('2900.00')->and($o['totals_are_estimate'])->toBeTrue();
    expect(($this->in)(fn () => DB::connection('tenant')->table('dining_tables')->where('id', $this->ids['T1'])->value('status')))->toBe('occupied');

    $o = ($this->req)('cashier', 'POST', "$b/orders/{$o['id']}/lines", ['version' => $o['version'], 'lines' => [($this->teaLine)(2)]])
        ->assertCreated()->json('data');
    expect($o['subtotal'])->toBe('3400.00')->and($o['tax_total'])->toBe('612.00');

    $bill = ($this->req)('cashier', 'POST', "$b/orders/{$o['id']}/bill", ['version' => $o['version']])->assertCreated()->json('data');
    expect($bill['bill_number'])->toMatch('/^B\d{8}-0001$/')->and($bill['grand_total'])->toBe('4012.00')->and($bill['balance_due'])->toBe('4012.00')
        ->and($bill['lines'])->toHaveCount(2)->and($bill['lines'][0]['description'])->toBe('Chicken Kottu (Regular) + Mild, Extra egg');

    $pay = ($this->req)('cashier', 'POST', "$b/bills/{$bill['id']}/payments", ['version' => $o['version'] + 1, 'payments' => [
        ['method' => 'card', 'amount' => '2000.00', 'reference' => '4821'],
        ['method' => 'cash', 'amount' => '2012.00', 'tendered' => '2500.00'],
    ]], ['Idempotency-Key' => ($this->uuid)()])->assertCreated()->json('data');
    expect($pay['order_status'])->toBe('paid')->and($pay['bill']['status'])->toBe('paid')->and($pay['bill']['balance_due'])->toBe('0.00')
        ->and($pay['payments'][0]['tendered'])->toBeNull()->and($pay['payments'][0]['change_due'])->toBeNull()
        ->and($pay['payments'][1]['change_due'])->toBe('488.00');
    expect(($this->in)(fn () => DB::connection('tenant')->table('dining_tables')->where('id', $this->ids['T1'])->value('status')))->toBe('available');

    $r = ($this->req)('cashier', 'GET', "$b/bills/{$bill['id']}/receipt")->assertOk()->json('data');
    expect($r['bill']['is_copy'])->toBeFalse()->and($r['payments'][0]['reference'])->toBe('****4821')
        ->and($r['payments'][1]['change_due'])->toBe('488.00')->and($r['bill']['table_code'])->toBe('T1')->and($r['taxes'][0]['name'])->toBe('VAT 18%');
    expect(($this->req)('cashier', 'POST', "$b/bills/{$bill['id']}/receipt/printed")->assertOk()->json('data.print_count'))->toBe(1);
    // Reprint needs receipts.reprint: cashier blocked, manager allowed and audited.
    ($this->req)('cashier', 'POST', "$b/bills/{$bill['id']}/receipt/printed")->assertForbidden();
    expect(($this->req)('manager', 'POST', "$b/bills/{$bill['id']}/receipt/printed")->assertOk()->json('data.print_count'))->toBe(2);
    expect(($this->req)('cashier', 'GET', "$b/bills/{$bill['id']}/receipt")->json('data.bill.is_copy'))->toBeTrue();
    expect(($this->in)(fn () => DB::connection('tenant')->table('audit_logs')->where('action', 'receipt_reprinted')->count()))->toBe(1);

    $list = ($this->req)('kitchen', 'GET', "$b/orders?status=paid")->assertOk();
    expect($list->json('meta.total'))->toBe(1)->and($list->json('data.0'))->not->toHaveKey('lines');
});

it('keeps the snapshot price after the menu changes (spec 6.2)', function () {
    $b = "/branches/{$this->main->id}";
    $o = ($this->req)('cashier', 'POST', "$b/orders", ['order_type' => 'takeaway', 'lines' => [($this->teaLine)()]])->assertCreated()->json('data');
    ($this->in)(fn () => DB::connection('tenant')->table('item_variants')->where('id', $this->ids['tea'])->update(['base_price' => 400]));
    $o = ($this->req)('cashier', 'POST', "$b/orders/{$o['id']}/lines", ['version' => $o['version'], 'lines' => [($this->teaLine)()]])->json('data');
    expect(collect($o['lines'])->pluck('unit_price')->all())->toBe(['250.00', '400.00']);
    $bill = ($this->req)('cashier', 'POST', "$b/orders/{$o['id']}/bill", ['version' => $o['version']])->json('data');
    expect(collect($bill['lines'])->pluck('unit_price')->all())->toBe(['250.00', '400.00'])->and($bill['subtotal'])->toBe('650.00');
});

it('calculates tax to the cent (spec 6.3)', function () {
    $b = "/branches/{$this->main->id}";
    // Service charge + exclusive VAT + 10% order discount (manager may approve): the spec 5.2 example.
    ($this->linkTax)($this->ids['kottuItem'], $this->ids['sc']);
    $o = ($this->req)('manager', 'POST', "$b/orders", ['order_type' => 'dine_in', 'table_id' => $this->ids['T2'], 'lines' => [($this->kottuLine)()]])->json('data');
    $o = ($this->req)('cashier', 'PUT', "$b/orders/{$o['id']}/discount", ['version' => $o['version'], 'type' => 'percent', 'value' => '10', 'reason' => 'Regular guest'])
        ->assertOk()->json('data');
    $bill = ($this->req)('cashier', 'POST', "$b/orders/{$o['id']}/bill", ['version' => $o['version']])->assertCreated()->json('data');
    expect([$bill['subtotal'], $bill['discount_total'], $bill['service_charge_total'], $bill['tax_total'], $bill['grand_total']])
        ->toBe(['2900.00', '290.00', '261.00', '516.78', '3387.78']);
    expect(collect($bill['taxes'])->map(fn ($t) => [$t['tax_type'], $t['taxable_amount'], $t['tax_amount']])->all())
        ->toBe([['service_charge', '2610.00', '261.00'], ['tax', '2871.00', '516.78']]);
    expect($bill['lines'][0]['total_amount'])->toBe('3387.78');

    // Takeaway: no service charge even when linked.
    $o = ($this->req)('cashier', 'POST', "$b/orders", ['order_type' => 'takeaway', 'lines' => [($this->kottuLine)(1)]])->json('data');
    expect([$o['service_charge_total'], $o['tax_total'], $o['grand_total']])->toBe(['0.00', '261.00', '1711.00']);

    // Inclusive VAT on tea: extracted, not added.
    ($this->unlinkTaxes)($this->ids['teaItem']);
    $incl = ($this->in)(fn () => TaxProfile::forceCreate(['branch_id' => $this->main->id, 'tax_name' => 'VAT incl', 'rate' => 18,
        'tax_type' => 'tax', 'is_inclusive' => true, 'is_active' => true])->id);
    ($this->linkTax)($this->ids['teaItem'], $incl);
    [, $bill] = ($this->billed)(['order_type' => 'takeaway', 'lines' => [($this->teaLine)()]]);
    expect([$bill['tax_total'], $bill['tax_inclusive_total'], $bill['grand_total']])->toBe(['0.00', '38.14', '250.00'])
        ->and($bill['taxes'][0]['is_inclusive'])->toBeTrue();

    // No tax links: zero tax, not an error.
    ($this->unlinkTaxes)($this->ids['teaItem']);
    [, $bill] = ($this->billed)(['order_type' => 'takeaway', 'lines' => [($this->teaLine)(3)]]);
    expect([$bill['tax_total'], $bill['grand_total']])->toBe(['0.00', '750.00'])->and($bill['taxes'])->toBe([]);

    // Line discount (fixed) before tax.
    $o = ($this->req)('cashier', 'POST', "$b/orders", ['order_type' => 'takeaway', 'lines' => [($this->kottuLine)()]])->json('data');
    $o = ($this->req)('cashier', 'PUT', "$b/orders/{$o['id']}/lines/{$o['lines'][0]['id']}/discount",
        ['version' => $o['version'], 'type' => 'fixed', 'value' => '100', 'reason' => 'Late food'])->assertOk()->json('data');
    expect([$o['lines'][0]['discount_amount'], $o['discount_total'], $o['tax_total'], $o['grand_total']])->toBe(['100.00', '100.00', '504.00', '3304.00']);
});

it('numbers orders per branch per day and restarts on a new day (spec 6.4)', function () {
    $mk = fn ($branch) => ($this->req)($branch === $this->main ? 'cashier' : 'owner', 'POST', "/branches/{$branch->id}/orders", ['order_type' => 'takeaway'])
        ->assertCreated()->json('data.order_number');
    $a = $mk($this->main);
    $b = $mk($this->main);
    $k = $mk($this->kandy);
    expect([substr($a, -4), substr($b, -4), substr($k, -4)])->toBe(['0001', '0002', '0001']);

    $this->travel(1)->days();
    $this->tokens = []; // tokens expire across the day jump in tests
    expect(substr($mk($this->main), -4))->toBe('0001');
    expect(($this->in)(fn () => Order::query()->distinct()->count('business_date')))->toBe(2);
});
