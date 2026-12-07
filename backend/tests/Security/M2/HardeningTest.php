<?php

use App\Core\Tenant\TenantManager;
use App\Modules\Users\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

// Aegis M2 review follow-ups: login IP limit (M2), current password on self-change (M3),
// case-insensitive unique email (L1).

beforeEach(function () {
    $this->pw = 'Demo-Pass-123!';
    config(['rms.demo_password' => $this->pw]);
    $this->t = $this->newTenant('Hardening Cafe');
    expect(Artisan::call('rms:demo', ['--slug' => $this->t->slug]))->toBe(0);
    $this->in = fn (Closure $fn) => app(TenantManager::class)->run($this->t, $fn);
    $this->email = fn (string $who) => "{$who}@{$this->t->slug}.test";
    $this->call = function (string $method, string $uri, ?string $token, array $body = []) {
        app('auth')->forgetGuards();
        $headers = ['X-Tenant' => $this->t->slug, 'Accept' => 'application/json'];
        if ($token) {
            $headers['Authorization'] = "Bearer {$token}";
        }

        return $this->json($method, "/api/v1{$uri}", $body, $headers);
    };
});

it('M2: limits login attempts per IP across many emails', function () {
    // Each email is tried once, so the per-email limit (5) never trips; the per-IP one (20) must.
    for ($i = 1; $i <= 20; $i++) {
        ($this->call)('POST', '/auth/login', null, ['email' => "spray{$i}@x.test", 'password' => 'wrong-password-1'])
            ->assertStatus(401);
    }

    ($this->call)('POST', '/auth/login', null, ['email' => 'spray21@x.test', 'password' => 'wrong-password-1'])
        ->assertStatus(429);
});

it('M3: needs the current password to change your own password', function () {
    $token = ($this->call)('POST', '/auth/login', null, ['email' => ($this->email)('owner'), 'password' => $this->pw])
        ->assertOk()->json('data.token');
    $me = ($this->in)(fn () => User::query()->where('email', ($this->email)('owner'))->firstOrFail());
    $new = 'New-Pass-456!xyz';

    ($this->call)('PATCH', "/users/{$me->id}", $token, ['password' => $new])
        ->assertStatus(422)->assertJsonValidationErrors('current_password', 'error.details');
    ($this->call)('PATCH', "/users/{$me->id}", $token, ['password' => $new, 'current_password' => 'wrong-password-1'])
        ->assertStatus(422)->assertJsonValidationErrors('current_password', 'error.details');

    $hash = ($this->in)(fn () => User::query()->findOrFail($me->id)->password_hash);
    expect(Hash::check($this->pw, $hash))->toBeTrue();

    ($this->call)('PATCH', "/users/{$me->id}", $token, ['password' => $new, 'current_password' => $this->pw])
        ->assertOk();
    ($this->call)('POST', '/auth/login', null, ['email' => ($this->email)('owner'), 'password' => $new])
        ->assertOk();
});

it('M3: lets a manager reset someone else\'s password without theirs', function () {
    $token = ($this->call)('POST', '/auth/login', null, ['email' => ($this->email)('owner'), 'password' => $this->pw])
        ->assertOk()->json('data.token');
    $cashier = ($this->in)(fn () => User::query()->where('email', ($this->email)('cashier'))->firstOrFail());

    ($this->call)('PATCH', "/users/{$cashier->id}", $token, ['password' => 'Reset-Pass-789!'])->assertOk();
});

it('L1: stores emails lowercase and refuses a case-only duplicate', function () {
    ($this->in)(function () {
        $user = User::create(['name' => 'Mixed', 'email' => 'Mixed.Case@Example.TEST', 'password_hash' => 'Some-Pass-123!']);
        expect($user->refresh()->email)->toBe('mixed.case@example.test');

        // Bypass the model mutator: the database itself must reject it.
        expect(fn () => DB::connection('tenant')->table('users')->insert([
            'id' => (string) Str::uuid7(), 'name' => 'Dup', 'email' => 'MIXED.case@example.test',
            'password_hash' => 'x', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]))->toThrow(QueryException::class);
    });
});
