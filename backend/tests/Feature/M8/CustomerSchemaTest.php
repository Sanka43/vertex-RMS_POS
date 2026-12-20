<?php

use App\Core\Platform\PlatformAccessToken;
use App\Modules\Business\Business;
use App\Modules\Customers\Customer;
use App\Modules\Customers\CustomerSequence;
use App\Modules\Users\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

require_once __DIR__.'/../M4/Setup.php';

/** M8 schema (docs/m8-spec.md "Migrations"): customers constraints, order link, sequence, report indexes, platform tokens. */
beforeEach(function () {
    m4Setup($this);
    $this->db = fn () => DB::connection('tenant');
    $this->ctx = ($this->in)(fn () => [
        'business' => Business::query()->orderBy('created_at')->value('id'),
        'user' => User::query()->orderBy('created_at')->value('id'),
    ]);
    $this->customer = fn (array $extra = []) => ($this->in)(fn () => Customer::create($extra + ['business_id' => $this->ctx['business'],
        'customer_code' => 'C-'.Str::random(6), 'first_name' => 'Nimal', 'created_by' => $this->ctx['user']]));
    $this->refused = fn (Closure $fn) => expect(fn () => ($this->in)($fn))->toThrow(QueryException::class);
});

it('keeps customer codes unique per business and checks status, name and anonymised_at', function () {
    ($this->customer)(['customer_code' => 'C-000001']);
    ($this->refused)(fn () => ($this->customer)(['customer_code' => 'C-000001']));
    ($this->refused)(fn () => ($this->customer)(['status' => 'deleted']));
    ($this->refused)(fn () => ($this->customer)(['first_name' => '  ']));
    ($this->refused)(fn () => ($this->customer)(['status' => 'anonymised', 'first_name' => '']));
    ($this->refused)(fn () => ($this->customer)(['anonymised_at' => now()]));
    ($this->customer)(['status' => 'anonymised', 'first_name' => '', 'anonymised_at' => now()]);
});

it('allows one active phone and email per business, ignoring anonymised customers and email case', function () {
    $c = ($this->customer)(['phone' => '+94771234567', 'email' => 'nimal@example.lk']);
    ($this->refused)(fn () => ($this->customer)(['phone' => '+94771234567']));
    ($this->refused)(fn () => ($this->customer)(['email' => 'NIMAL@example.lk']));
    ($this->customer)(['phone' => null, 'email' => null]);
    ($this->customer)(['phone' => null]);

    ($this->in)(fn () => $c->update(['status' => 'anonymised', 'first_name' => '', 'anonymised_at' => now()]));
    ($this->customer)(['phone' => '+94771234567', 'email' => 'nimal@example.lk']);
});

it('never deletes customers in the model or the database', function () {
    $c = ($this->customer)();
    expect(fn () => ($this->in)(fn () => $c->delete()))->toThrow(LogicException::class);
    ($this->refused)(fn () => ($this->db)()->table('customers')->where('id', $c->id)->delete());
    expect(($this->in)(fn () => Customer::query()->count()))->toBe(1);
});

it('links an order only to a customer of the same business', function () {
    [$o] = ($this->billed)(['order_type' => 'takeaway', 'lines' => [($this->teaLine)(1)]]);
    $c = ($this->customer)();
    ($this->in)(fn () => ($this->db)()->table('orders')->where('id', $o['id'])->update(['customer_id' => $c->id]));
    expect(($this->in)(fn () => ($this->db)()->table('orders')->where('id', $o['id'])->value('customer_id')))->toBe($c->id);

    $other = ($this->in)(function () {
        $id = (string) Str::uuid();
        $row = (array) ($this->db)()->table('businesses')->where('id', $this->ctx['business'])->first();
        ($this->db)()->table('businesses')->insert(array_merge($row, ['id' => $id, 'business_code' => 'OTHER'.Str::random(4), 'name' => 'Other Co']));

        return Customer::create(['business_id' => $id, 'customer_code' => 'C-000001', 'first_name' => 'Kamal', 'created_by' => $this->ctx['user']])->id;
    });
    ($this->refused)(fn () => ($this->db)()->table('orders')->where('id', $o['id'])->update(['customer_id' => $other]));
    ($this->refused)(fn () => ($this->db)()->table('orders')->where('id', $o['id'])->update(['customer_id' => (string) Str::uuid()]));
});

it('hands out sequential customer codes per business', function () {
    $codes = ($this->in)(fn () => DB::connection('tenant')->transaction(fn () => [
        CustomerSequence::next($this->ctx['business']), CustomerSequence::next($this->ctx['business']),
    ]));
    expect($codes)->toBe(['C-000001', 'C-000002']);
    expect(($this->in)(fn () => ($this->db)()->table('business_customer_sequences')->value('last_number')))->toBe(2);
});

it('creates the reporting indexes as partial indexes', function () {
    $defs = ($this->in)(fn () => collect(($this->db)()->select("SELECT indexname, indexdef FROM pg_indexes WHERE indexname IN
        ('order_lines_voided_index','payments_voided_index','bills_voided_index','orders_cancelled_index','orders_customer_index')"))
        ->pluck('indexdef', 'indexname')->all());
    expect(array_keys($defs))->toHaveCount(5);
    foreach (['order_lines_voided_index', 'payments_voided_index', 'bills_voided_index', 'orders_cancelled_index'] as $name) {
        expect($defs[$name])->toContain('WHERE');
    }
});

it('stores platform tokens in the control database', function () {
    expect(Schema::connection('control')->hasColumns('platform_access_tokens',
        ['id', 'tokenable_type', 'tokenable_id', 'name', 'token', 'abilities', 'last_used_at', 'expires_at']))->toBeTrue();
    $t = new PlatformAccessToken(['name' => 'web', 'token' => hash('sha256', 'x')]);
    $t->tokenable_type = 'platform_user';
    $t->tokenable_id = (string) Str::uuid();
    $t->save();
    expect(PlatformAccessToken::query()->whereKey($t->id)->exists())->toBeTrue();
    expect(fn () => PlatformAccessToken::create(['name' => 'dup', 'token' => hash('sha256', 'x'), 'tokenable_type' => 'p', 'tokenable_id' => (string) Str::uuid()]))
        ->toThrow(QueryException::class);
});
