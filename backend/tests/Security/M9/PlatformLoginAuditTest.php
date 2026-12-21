<?php

use App\Core\Platform\PlatformUser;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../../Feature/M8/PlatformSetup.php';

beforeEach(function () {
    platformSetup($this);
    $this->admin = ($this->operator)('admin@platform.test');
    $this->adminId = PlatformUser::query()->where('email', 'admin@platform.test')->value('id');
    $this->travel(2)->minutes(); // the sign-in above used one attempt
    $this->try = fn (mixed $email, string $password = 'Typed-Secret-1') => $this->postJson('/api/v1/platform/auth/login', ['email' => $email, 'password' => $password]);
    $this->rows = fn () => DB::connection('control')->table('platform_audit_logs')->where('action', 'platform.login_failed')->orderBy('id')->get()
        ->map(fn ($r) => ['user_id' => $r->user_id, 'entity_id' => $r->entity_id] + json_decode($r->metadata, true))->all();
});

it('audits a wrong password, a disabled account and an unknown email by reason, without what was typed', function () {
    ($this->try)('admin@platform.test')->assertStatus(401);
    PlatformUser::query()->whereKey($this->adminId)->update(['status' => 'disabled']);
    ($this->try)('admin@platform.test', $this->ppw)->assertStatus(401);
    ($this->try)('MyPassword@Home.test')->assertStatus(401);
    ($this->try)('mypassword@home.test')->assertStatus(401);

    [$wrong, $disabled, $ghost, $again] = ($this->rows)();
    expect($wrong)->toEqual(['user_id' => null, 'entity_id' => $this->adminId, 'ip' => '127.0.0.1', 'reason' => 'wrong_password'])
        ->and($disabled['reason'])->toBe('account_disabled')->and($disabled['entity_id'])->toBe($this->adminId)
        ->and($ghost['reason'])->toBe('unknown_email')->and($ghost['entity_id'])->toBeNull()
        // The same email can be recognised, but only with the key.
        ->and($ghost['email_hash'])->toBe($again['email_hash'])->toHaveLength(64)
        ->not->toBe(hash('sha256', 'mypassword@home.test'));

    $stored = strtolower(DB::connection('control')->table('platform_audit_logs')->get()->toJson());
    expect($stored)->not->toContain('mypassword')->not->toContain('typed-secret')->not->toContain(strtolower($this->ppw));
});

it('writes one row per window while an account is throttled', function () {
    foreach (range(1, 5) as $i) {
        ($this->try)('admin@platform.test')->assertStatus(401);
    }
    foreach (range(1, 10) as $i) {
        ($this->try)('admin@platform.test')->assertStatus(429)->assertJsonPath('error.code', 'too_many_requests')->assertHeader('Retry-After');
    }
    $throttled = fn () => array_values(array_filter(($this->rows)(), fn ($r) => $r['reason'] === 'throttled'));
    expect(($this->rows)())->toHaveCount(6)->and($throttled())->toHaveCount(1)
        ->and($throttled()[0])->toEqual(['user_id' => null, 'entity_id' => $this->adminId, 'ip' => '127.0.0.1', 'reason' => 'throttled', 'limit' => 'email']);

    $this->travel(61)->seconds();
    foreach (range(1, 5) as $i) {
        ($this->try)('admin@platform.test')->assertStatus(401);
    }
    ($this->try)('admin@platform.test')->assertStatus(429);
    ($this->try)('admin@platform.test')->assertStatus(429);
    expect($throttled())->toHaveCount(2);
});

it('writes one row when one address tries many emails', function () {
    foreach (range(1, 20) as $i) {
        ($this->try)("ghost{$i}@platform.test")->assertStatus(401);
    }
    foreach (range(21, 30) as $i) {
        ($this->try)("ghost{$i}@platform.test")->assertStatus(429);
    }
    $throttled = array_values(array_filter(($this->rows)(), fn ($r) => $r['reason'] === 'throttled'));
    expect(($this->rows)())->toHaveCount(21)->and($throttled)->toHaveCount(1)->and($throttled[0]['limit'])->toBe('ip');
});

it('survives an email that is not a text value, also while throttled', function () {
    foreach (range(1, 5) as $i) {
        ($this->try)(['a' => 'b'])->assertStatus(422);
    }
    ($this->try)(['a' => 'b'])->assertStatus(429);
    foreach (range(1, 5) as $i) {
        ($this->try)("bad\0mail")->assertStatus(422);
    }
    ($this->try)("bad\0mail")->assertStatus(429);
});
