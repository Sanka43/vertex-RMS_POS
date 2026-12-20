<?php

use App\Core\Http\RuleViolation;
use App\Core\Licensing\SubscriptionService;
use App\Modules\Customers\CustomerService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/Setup.php';

/** docs/m8-spec.md "Customers API" and "POS link". */
beforeEach(function () {
    m8Setup($this);
    $this->create = fn (array $body, string $who = 'cashier') => ($this->req)($who, 'POST', '/customers', $body);
    $this->nimal = fn () => ($this->create)(['first_name' => 'Nimal', 'last_name' => 'Perera', 'phone' => '077 123 4567', 'email' => 'nimal@example.lk'])
        ->assertCreated()->json('data');
    $this->audits = fn (string $action) => ($this->in)(fn () => DB::connection('tenant')->table('audit_logs')->where('action', $action)->count());
});

it('normalises Sri Lankan phone numbers and refuses junk', function () {
    expect(CustomerService::normalisePhone('0771234567'))->toBe('+94771234567')
        ->and(CustomerService::normalisePhone('94771234567'))->toBe('+94771234567')
        ->and(CustomerService::normalisePhone('+94 77 123-4567'))->toBe('+94771234567')
        ->and(CustomerService::normalisePhone('+447911123456'))->toBe('+447911123456')
        ->and(CustomerService::normalisePhone(''))->toBeNull();
    expect(fn () => CustomerService::normalisePhone('12ab'))->toThrow(RuleViolation::class);
    expect(fn () => CustomerService::normalisePhone('077123'))->toThrow(RuleViolation::class);
});

it('creates customers with codes, offers the existing one on a taken phone, and searches', function () {
    $c = ($this->nimal)();
    expect($c['phone'])->toBe('+94771234567')->and($c['customer_code'])->toBe('C-000001')->and(($this->audits)('customer.created'))->toBe(1);

    ($this->create)(['first_name' => 'Other', 'phone' => '+94771234567'])->assertStatus(409)
        ->assertJsonPath('error.code', 'phone_taken')->assertJsonPath('error.details.customer_id', $c['id']);
    ($this->create)(['first_name' => 'Other', 'email' => 'NIMAL@example.lk'])->assertStatus(409)->assertJsonPath('error.code', 'email_taken');
    ($this->create)(['first_name' => 'Bad', 'phone' => 'abc'])->assertStatus(422)->assertJsonPath('error.code', 'phone_invalid');
    ($this->create)(['first_name' => '   '])->assertStatus(422);
    ($this->create)(['first_name' => 'Sunil'])->assertCreated()->assertJsonPath('data.customer_code', 'C-000002');

    foreach (['0771234567', 'perera', 'C-000001', 'nimal@'] as $q) {
        expect(($this->req)('cashier', 'GET', '/customers?q='.urlencode($q))->assertOk()->json('data.*.id'))->toBe([$c['id']]);
    }
    expect(($this->req)('cashier', 'GET', '/customers')->json('meta.total'))->toBe(2);
});

it('attaches a customer on the POS and computes visits and spend net of refunds', function () {
    $c = ($this->nimal)();
    [$o, $bill] = ($this->paid)([($this->kottuLine)(2)]);
    // Paid orders cannot change customer.
    ($this->req)('cashier', 'PATCH', "{$this->b}/orders/{$o['id']}", ['version' => ($this->version)($o['id']), 'customer_id' => $c['id']])
        ->assertStatus(422)->assertJsonPath('error.code', 'order_not_open');

    // Attach on create (open) and on a billed order.
    $o2 = ($this->req)('cashier', 'POST', "{$this->b}/orders", ['order_type' => 'takeaway', 'customer_id' => $c['id'], 'lines' => [($this->kottuLine)(2)]])
        ->assertCreated()->assertJsonPath('data.customer_id', $c['id'])->assertJsonPath('data.customer_name', 'Nimal Perera')
        ->assertJsonPath('data.customer_phone', '+94771234567')->json('data');
    [$o3, $bill3] = ($this->billed)(['order_type' => 'takeaway', 'lines' => [($this->teaLine)(1)]]);
    ($this->req)('cashier', 'PATCH', "{$this->b}/orders/{$o3['id']}", ['version' => ($this->version)($o3['id']), 'customer_id' => $c['id']])
        ->assertOk()->assertJsonPath('data.customer_id', $c['id']);
    ($this->req)('cashier', 'PATCH', "{$this->b}/orders/{$o3['id']}", ['version' => ($this->version)($o3['id']), 'customer_id' => $c['id'], 'note' => 'x'])
        ->assertStatus(422); // other fields still need an open order
    expect(($this->audits)('customer.attached'))->toBe(2);

    $bill2 = ($this->req)('cashier', 'POST', "{$this->b}/orders/{$o2['id']}/bill", ['version' => ($this->version)($o2['id'])])->assertCreated()->json('data');
    ($this->pay)($o2['id'], $bill2['id'], [['cash', $bill2['grand_total']]]);
    $refund = ($this->refund)($o2['id'], [['bill_line_id' => $bill2['lines'][0]['id'], 'quantity' => 1]])['refund'];

    $show = ($this->req)('cashier', 'GET', "/customers/{$c['id']}")->assertOk()->json('data');
    expect($show['visit_count'])->toBe(1) // o3 is billed, not paid
        ->and($show['total_spend'])->toBe(bcsub($bill2['grand_total'], $refund['amount'], 2))
        ->and($show['recent_orders'])->toHaveCount(2);

    // Receipt carries the name only.
    $receipt = json_encode(($this->req)('cashier', 'GET', "{$this->b}/bills/{$bill2['id']}/receipt")->assertOk()->json('data'));
    expect($receipt)->not->toContain('nimal@example.lk');
});

it('refuses inactive customers and customers of another business on the POS', function () {
    $c = ($this->nimal)();
    ($this->req)('manager', 'PATCH', "/customers/{$c['id']}", ['status' => 'inactive'])->assertOk();
    ($this->req)('cashier', 'POST', "{$this->b}/orders", ['order_type' => 'takeaway', 'customer_id' => $c['id']])
        ->assertStatus(422)->assertJsonPath('error.code', 'customer_inactive');
    ($this->req)('cashier', 'POST', "{$this->b}/orders", ['order_type' => 'takeaway', 'customer_id' => (string) Str::uuid()])->assertNotFound();
});

it('lets the cashier create and edit but not anonymise; anonymise clears snapshots and keeps money', function () {
    $c = ($this->nimal)();
    ($this->req)('cashier', 'PATCH', "/customers/{$c['id']}", ['last_name' => 'Silva'])->assertOk()->assertJsonPath('data.last_name', 'Silva');
    ($this->req)('cashier', 'POST', "/customers/{$c['id']}/anonymise", ['reason' => 'Asked'])->assertForbidden();
    ($this->req)('kitchen', 'GET', '/customers')->assertForbidden();

    $o = ($this->req)('cashier', 'POST', "{$this->b}/orders", ['order_type' => 'takeaway', 'customer_id' => $c['id'], 'lines' => [($this->teaLine)(1)]])->json('data');
    ($this->req)('manager', 'POST', "/customers/{$c['id']}/anonymise", [])->assertStatus(422);
    ($this->req)('manager', 'POST', "/customers/{$c['id']}/anonymise", ['reason' => 'Customer request'])->assertOk()
        ->assertJsonPath('data.status', 'anonymised')->assertJsonPath('data.phone', null)->assertJsonPath('data.first_name', '');
    $row = ($this->in)(fn () => DB::connection('tenant')->table('orders')->where('id', $o['id'])->first());
    expect($row->customer_name)->toBeNull()->and($row->customer_phone)->toBeNull()->and($row->customer_id)->toBe($c['id'])
        ->and($row->grand_total)->toBe($o['grand_total'])->and(($this->audits)('customer.anonymised'))->toBe(1);
    ($this->req)('manager', 'PATCH', "/customers/{$c['id']}", ['first_name' => 'Back'])->assertStatus(409)->assertJsonPath('error.code', 'customer_anonymised');
    // The phone is free again.
    ($this->create)(['first_name' => 'New', 'phone' => '0771234567'])->assertCreated();
});

it('audits consent changes', function () {
    $c = ($this->nimal)();
    ($this->req)('cashier', 'PUT', "/customers/{$c['id']}/consent", ['marketing_consent' => true])->assertOk()->assertJsonPath('data.marketing_consent', true);
    ($this->req)('cashier', 'PUT', "/customers/{$c['id']}/consent", ['marketing_consent' => true])->assertOk();
    expect(($this->audits)('customer.consent_changed'))->toBe(1);
});

it('limits stats to permitted branches and blocks customers when the module is off', function () {
    $c = ($this->nimal)();
    // A paid MAIN order counts for the MAIN cashier, not for the KANDY manager.
    $orderId = ($this->paid)([($this->teaLine)(1)])[0]['id'];
    ($this->in)(fn () => DB::connection('tenant')->table('orders')->where('id', $orderId)->update(['customer_id' => $c['id']]));
    expect(($this->req)('cashier', 'GET', "/customers/{$c['id']}")->json('data.visit_count'))->toBe(1)
        ->and(($this->req)('kandy.manager', 'GET', "/customers/{$c['id']}")->json('data.visit_count'))->toBe(0);

    app(SubscriptionService::class)->subscribe($this->tenant, 'starter');
    ($this->req)('owner', 'GET', '/customers')->assertForbidden()->assertJsonPath('error.code', 'module_not_licensed');
    ($this->report)('owner', 'sales-summary')->assertOk();
});
