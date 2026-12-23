<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../M4/Setup.php';

/** Aegis c1 blocker: erasing a customer also clears the delivery address on their orders and in saved idempotent replies. */
beforeEach(fn () => m4Setup($this));

it('clears the delivery address from the order and the saved Idempotency-Key reply on erase', function () {
    $c = ($this->req)('cashier', 'POST', '/customers', ['first_name' => 'Nimal', 'phone' => '0771234567'])->assertCreated()->json('data');
    $o = ($this->req)('cashier', 'POST', "/branches/{$this->main->id}/orders", ['order_type' => 'delivery', 'customer_id' => $c['id'],
        'customer_name' => 'Nimal', 'customer_phone' => '0771234567', 'delivery_address' => '12 Galle Road, Colombo 3'],
        ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data');
    $saved = fn () => ($this->in)(fn () => DB::connection('tenant')->table('idempotency_keys')->whereRaw('response_body::text LIKE ?', ["%{$o['id']}%"])->value('response_body'));
    expect($o['customer_id'])->toBe($c['id'])->and($saved())->toContain('Galle Road');

    ($this->req)('owner', 'POST', "/customers/{$c['id']}/anonymise", ['reason' => 'Customer request'])->assertOk();

    expect(($this->in)(fn () => DB::connection('tenant')->table('orders')->where('id', $o['id'])->value('delivery_address')))->toBeNull()
        ->and($saved())->not->toBeNull()->not->toContain('Galle Road')->not->toContain('0771234567');
});
