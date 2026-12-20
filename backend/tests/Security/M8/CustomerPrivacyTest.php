<?php

use App\Core\Licensing\SubscriptionService;
use App\Modules\Reports\Csv;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../../Feature/M8/Setup.php';

/** Personal data, module gate and CSV safety of M8 (docs/m8-spec.md decisions 11-17). */
beforeEach(function () {
    m8Setup($this);
    $this->customer = fn (array $extra = []) => ($this->req)('cashier', 'POST', '/customers',
        $extra + ['first_name' => 'Zebulon', 'last_name' => 'Quist', 'phone' => '0779998877'])->assertCreated()->json('data');
    $this->order = fn (array $extra, array $headers = []) => ($this->req)('cashier', 'POST', "{$this->b}/orders",
        $extra + ['order_type' => 'takeaway', 'lines' => [($this->teaLine)(1)]], $headers);
    $this->patch = fn (array $order, array $body) => ($this->req)('cashier', 'PATCH', "{$this->b}/orders/{$order['id']}",
        ['version' => ($this->version)($order['id'])] + $body);
    /** Everything the tenant database still holds in these tables, as text. */
    $this->dump = fn (string ...$tables) => ($this->in)(fn () => implode("\n", array_map(
        fn ($t) => DB::connection('tenant')->table($t)->get()->toJson(), $tables)));
});

it('leaves no name or phone in orders, audit rows or stored replays after anonymise', function () {
    $c = ($this->customer)();
    $key = ['Idempotency-Key' => (string) Str::uuid()];
    $body = ['customer_id' => $c['id']];
    $created = ($this->order)($body, $key)->assertCreated()->assertJsonPath('data.customer_name', 'Zebulon Quist')->json('data');

    $later = ($this->order)([])->json('data');
    ($this->patch)($later, $body)->assertOk()->assertJsonPath('data.customer_phone', '+94779998877');
    expect(($this->dump)('idempotency_keys'))->toContain('Zebulon');

    ($this->req)('owner', 'POST', "/customers/{$c['id']}/anonymise", ['reason' => 'Customer request'])->assertOk();

    expect(($this->dump)('orders', 'customers', 'audit_logs', 'idempotency_keys'))
        ->not->toContain('Zebulon')->not->toContain('Quist')->not->toContain('779998877');
    // The retry is still recognised as the same order.
    ($this->order)($body, $key)->assertCreated()->assertHeader('Idempotent-Replayed', 'true')
        ->assertJsonPath('data.id', $created['id'])->assertJsonPath('data.customer_name', null);
});

it('lets only business-wide roles anonymise, not a manager of one branch', function () {
    $c = ($this->customer)();
    $url = "/customers/{$c['id']}";
    ($this->req)('manager', 'GET', $url)->assertOk()->assertJsonPath('data.can_anonymise', false);
    ($this->req)('manager', 'POST', "{$url}/anonymise", ['reason' => 'Asked'])->assertForbidden();
    ($this->req)('manager', 'GET', $url)->assertJsonPath('data.status', 'active')->assertJsonPath('data.first_name', 'Zebulon');

    // The same manager role, now given for the whole business.
    ($this->in)(fn () => DB::connection('tenant')->table('user_roles')
        ->where('user_id', DB::connection('tenant')->table('users')->where('email', "manager@{$this->tenant->slug}.test")->value('id'))
        ->update(['business_id' => $this->biz, 'branch_id' => null]));
    ($this->req)('manager', 'GET', $url)->assertJsonPath('data.can_anonymise', true);
    ($this->req)('manager', 'POST', "{$url}/anonymise", ['reason' => 'Asked'])->assertOk()->assertJsonPath('data.status', 'anonymised');
    ($this->req)('manager', 'GET', $url)->assertJsonPath('data.can_anonymise', false);
});

it('keeps typed-in names out of the audit log but records that they changed', function () {
    $o = ($this->order)(['customer_name' => 'Typed Person', 'customer_phone' => '0712223334'])->json('data');
    ($this->patch)($o, ['customer_name' => 'Another Person'])->assertOk()->assertJsonPath('data.customer_name', 'Another Person');

    expect(($this->dump)('audit_logs'))->not->toContain('Typed Person')->not->toContain('Another Person')->not->toContain('0712223334')
        ->toContain('customer_name')->toContain('[redacted]');
});

it('clears the snapshot when a customer is removed, but not a name that was typed in', function () {
    $c = ($this->customer)();
    $linked = ($this->order)(['customer_id' => $c['id']])->json('data');
    ($this->patch)($linked, ['customer_id' => null])->assertOk()
        ->assertJsonPath('data.customer_id', null)->assertJsonPath('data.customer_name', null)->assertJsonPath('data.customer_phone', null);

    $typed = ($this->order)(['customer_name' => 'Walk In'])->json('data');
    ($this->patch)($typed, ['customer_id' => null])->assertOk()->assertJsonPath('data.customer_name', 'Walk In');
});

it('refuses to link a customer on the POS when the plan has no customers module', function () {
    $c = ($this->customer)();
    $linked = ($this->order)(['customer_id' => $c['id']])->json('data');
    $plain = ($this->order)([])->json('data');
    app(SubscriptionService::class)->subscribe($this->tenant, 'starter');

    ($this->order)(['customer_id' => $c['id']])->assertForbidden()->assertJsonPath('error.code', 'module_not_licensed');
    ($this->patch)($plain, ['customer_id' => $c['id']])->assertForbidden()->assertJsonPath('error.code', 'module_not_licensed');
    // Plain orders and removing a customer still work.
    ($this->order)([])->assertCreated();
    ($this->patch)($linked, ['customer_id' => null])->assertOk()->assertJsonPath('data.customer_id', null);
});

it('escapes spreadsheet formulas in CSV cells and leaves numbers alone', function () {
    foreach (['=1+1', '+SUM(A1)', '-cmd', '@x', "\t=1", "\r=1"] as $bad) {
        expect(Csv::cell($bad))->toBe("\"'{$bad}\"");
    }
    expect(Csv::cell('-12.50'))->toBe('"-12.50"')->and(Csv::cell('=HYPERLINK("http://x","y")'))->toBe('"\'=HYPERLINK(""http://x"",""y"")"');
});

it('escapes a formula that staff typed as a void reason in the exported report', function () {
    $o = ($this->order)([])->json('data');
    ($this->req)('manager', 'POST', "{$this->b}/orders/{$o['id']}/cancel", ['version' => $o['version'], 'reason' => '=1+cmd'])->assertOk();

    $csv = ($this->report)('manager', 'voids-refunds', ['format' => 'csv'])->assertOk()->getContent();
    expect($csv)->toContain("\"'=1+cmd\"")->not->toContain('"=1+cmd"');
});
