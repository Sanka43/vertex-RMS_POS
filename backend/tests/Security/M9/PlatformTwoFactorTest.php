<?php

use App\Core\Platform\LoginChallenge;
use App\Core\Platform\PlatformAccessToken;
use App\Core\Platform\PlatformUser;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

require_once __DIR__.'/../../Feature/M8/PlatformSetup.php';
require_once __DIR__.'/../../Feature/M9/BackupSetup.php';

const OPS = 'ops@platform.test';

beforeEach(function () {
    $this->freezeTime(); // no 30-second step ends in the middle of a test
    platformSetup($this);
    $this->control = fn (string $table) => DB::connection('control')->table($table);
    $this->userId = fn (string $email = OPS) => PlatformUser::query()->where('email', $email)->value('id');
    $this->audit = fn (string $action) => ($this->control)('platform_audit_logs')->where('action', $action)->orderBy('id')->get()
        ->map(fn ($r) => ['user_id' => $r->user_id, 'entity_id' => $r->entity_id] + json_decode($r->metadata, true))->all();
    $this->verify = fn (string $challenge, string $code, string $field = 'code') => ($this->p)(null, 'POST', '/auth/2fa/verify', ['challenge' => $challenge, $field => $code]);
    $this->secret = fn (string $email = OPS) => $this->factors[$email]['secret'];
    /** A six-digit code that is not valid now or one step either side. */
    $this->wrong = function (): string {
        $valid = array_map(fn ($s) => totpAt(($this->secret)(), $s), [-2, -1, 0, 1, 2]);
        for ($i = 0; in_array($code = sprintf('%06d', $i), $valid, true); $i++);

        return $code;
    };
    /** Send bodies to one endpoint from separate processes, all held at the operator's row lock and released together. */
    $this->together = function (string $uri, array $bodies): array {
        $db = DB::connection('control');
        $db->beginTransaction();
        $db->table('platform_users')->where('id', ($this->userId)())->lockForUpdate()->get();
        $processes = array_map(function (array $body) use ($uri) {
            $p = new Process([PHP_BINARY, __DIR__.'/post-once.php'], base_path(), timeout: 60);
            $p->setInput(json_encode(['uri' => "/api/v1/platform{$uri}", 'body' => $body]));
            $p->start();

            return $p;
        }, $bodies);
        $waiting = fn () => DB::connection('provisioner')->selectOne(
            "SELECT count(*) AS n FROM pg_stat_activity WHERE datname = ? AND wait_event_type = 'Lock'", [$db->getDatabaseName()])->n;
        for ($i = 0; $i < 300 && $waiting() < count($bodies); $i++) {
            usleep(100_000);
        }
        $overlapped = $waiting();
        $db->commit();
        $statuses = array_map(function (Process $p) {
            $p->wait();

            return (int) $p->getOutput() ?: $p->getErrorOutput().$p->getOutput();
        }, $processes);
        expect($overlapped)->toBe(count($bodies));
        sort($statuses);

        return $statuses;
    };
});

it('gives a challenge, not a token, and the challenge opens no other platform route', function () {
    ($this->createOperator)(OPS);
    $enroll = ($this->challenge)(OPS, 'enroll');
    expect(PlatformAccessToken::query()->count())->toBe(0);
    $id = LoginChallenge::query()->value('id');

    $verify = (function () {
        ($this->signIn)(OPS);

        return ($this->challenge)(OPS, 'verify');
    })();
    $routes = collect(app('router')->getRoutes()->getRoutes())->filter(fn ($r) => str_starts_with($r->uri(), 'api/v1/platform')
        && ! in_array($r->uri(), ['api/v1/platform/auth/login', 'api/v1/platform/auth/2fa/enroll', 'api/v1/platform/auth/2fa/confirm', 'api/v1/platform/auth/2fa/verify'], true));
    expect($routes->count())->toBeGreaterThan(10);
    foreach ($routes as $route) {
        $uri = substr(str_replace('{tenant}', '019b0000-0000-7000-8000-000000000000', $route->uri()), strlen('api/v1/platform'));
        foreach ([$enroll, $verify, "{$id}|{$verify}", "{$id}|".substr($verify, 0, 40)] as $bearer) {
            ($this->p)($bearer, $route->methods()[0], $uri, ['challenge' => $verify])->assertStatus(401)->assertJsonPath('error.code', 'unauthenticated');
        }
    }
    // Nor the other step.
    ($this->p)(null, 'POST', '/auth/2fa/enroll', ['challenge' => $verify])->assertStatus(401)->assertJsonPath('error.code', 'challenge_invalid');
    ($this->p)(null, 'POST', '/auth/2fa/confirm', ['challenge' => $verify, 'code' => '000000'])->assertStatus(401);
});

it('enrols before anything else, shows the recovery codes once and signs in', function () {
    ($this->createOperator)(OPS);
    $challenge = ($this->challenge)(OPS, 'enroll');

    // No key asked for yet: there is nothing a code could match.
    ($this->p)(null, 'POST', '/auth/2fa/confirm', ['challenge' => $challenge, 'code' => '000000'])->assertStatus(401);
    ($this->verify)($challenge, '000000')->assertStatus(401);

    $key = ($this->p)(null, 'POST', '/auth/2fa/enroll', ['challenge' => $challenge])->assertOk();
    $secret = $key->json('data.secret');
    expect($key->headers->get('Cache-Control'))->toContain('no-store')->and($secret)->toMatch('/^[A-Z2-7]{32}$/')
        ->and($key->json('data.otpauth_uri'))->toStartWith('otpauth://totp/')->toContain("secret={$secret}")->toContain('ops%40platform.test')
        ->and(($this->p)(null, 'POST', '/auth/2fa/enroll', ['challenge' => $challenge])->json('data.secret'))->toBe($secret);

    // Not on until a code is confirmed; another login gets another key.
    $second = ($this->challenge)(OPS, 'enroll');
    expect(($this->p)(null, 'POST', '/auth/2fa/enroll', ['challenge' => $second])->json('data.secret'))->not->toBe($secret);
    ($this->p)(null, 'POST', '/auth/2fa/confirm', ['challenge' => $challenge, 'code' => totpAt($secret, 5)])
        ->assertStatus(422)->assertJsonPath('error.code', 'code_invalid')->assertJsonPath('error.details.attempts_left', 4);

    $done = ($this->p)(null, 'POST', '/auth/2fa/confirm', ['challenge' => $challenge, 'code' => totpAt($secret)])->assertOk();
    expect($done->json('data.recovery_codes'))->toHaveCount(10)->each->toMatch('/^[a-z2-7]{4}(-[a-z2-7]{4}){3}$/')
        ->and($done->headers->get('Cache-Control'))->toContain('no-store')
        ->and(now()->parse($done->json('data.expires_at'))->diffInMinutes(now()->addHours(8), true))->toBeLessThan(1);
    ($this->p)($done->json('data.token'), 'GET', '/auth/me')->assertOk()->assertJsonPath('data.two_factor.recovery_codes_left', 10);
    ($this->p)($done->json('data.token'), 'GET', '/tenants')->assertOk();

    // The other half-finished enrolment cannot replace the key.
    ($this->p)(null, 'POST', '/auth/2fa/enroll', ['challenge' => $second])->assertStatus(401)->assertJsonPath('error.code', 'challenge_invalid');
    expect(($this->audit)('platform.2fa_enrolled'))->toEqual([['user_id' => ($this->userId)(), 'entity_id' => ($this->userId)(), 'ip' => '127.0.0.1']]);
});

it('signs in with a code once, with one step of drift, and ends the challenge', function () {
    ($this->operator)(OPS);
    $challenge = ($this->challenge)(OPS, 'verify');
    // The code that confirmed enrolment is already used.
    ($this->verify)($challenge, totpAt(($this->secret)()))->assertStatus(422)->assertJsonPath('error.code', 'code_invalid');
    $code = totpAt(($this->secret)(), 1);
    $token = ($this->verify)($challenge, $code)->assertOk()->assertJsonPath('data.recovery_codes_left', 10)->json('data.token');
    ($this->p)($token, 'GET', '/auth/me')->assertOk();

    ($this->verify)($challenge, totpAt(($this->secret)(), 1))->assertStatus(401)->assertJsonPath('error.code', 'challenge_invalid');
    // The same code through a new challenge, also after it has become the current one.
    ($this->verify)(($this->challenge)(OPS, 'verify'), $code)->assertStatus(422);
    $this->travel(30)->seconds();
    ($this->verify)(($this->challenge)(OPS, 'verify'), $code)->assertStatus(422);

    $this->travel(10)->minutes();
    ($this->verify)(($this->challenge)(OPS, 'verify'), totpAt(($this->secret)(), -1))->assertOk();
    $this->travel(10)->minutes();
    ($this->verify)(($this->challenge)(OPS, 'verify'), totpAt(($this->secret)(), -2))->assertStatus(422);
    ($this->verify)(($this->challenge)(OPS, 'verify'), totpAt(($this->secret)(), 2))->assertStatus(422);
});

it('accepts each recovery code once, however it is typed', function () {
    ($this->operator)(OPS);
    $codes = $this->factors[OPS]['recovery'];
    ($this->verify)(($this->challenge)(OPS, 'verify'), ' '.strtoupper(str_replace('-', ' ', $codes[0])).' ', 'recovery_code')
        ->assertOk()->assertJsonPath('data.recovery_codes_left', 9);
    ($this->verify)(($this->challenge)(OPS, 'verify'), $codes[0], 'recovery_code')->assertStatus(422)->assertJsonPath('error.code', 'code_invalid');
    ($this->verify)(($this->challenge)(OPS, 'verify'), '----', 'recovery_code')->assertStatus(422);

    // Another operator's code is worth nothing.
    ($this->operator)('other@platform.test');
    ($this->verify)(($this->challenge)('other@platform.test', 'verify'), $codes[1], 'recovery_code')->assertStatus(422);

    expect(($this->audit)('platform.2fa_recovery_used'))->toHaveCount(1)
        ->and(($this->audit)('platform.2fa_recovery_used')[0])->toMatchArray(['user_id' => ($this->userId)(), 'codes_left' => 9])
        ->and(collect(($this->audit)('platform.login'))->pluck('method')->all())->toBe(['totp', 'recovery_code', 'totp']);
});

it('lets only one of several parallel requests use the same code', function () {
    ($this->operator)(OPS);
    $tokens = PlatformAccessToken::query()->count();

    // One recovery code, three challenges.
    $bodies = fn (string $field, string $code) => array_map(fn () => ['challenge' => ($this->challenge)(OPS, 'verify'), $field => $code], range(1, 3));
    expect(($this->together)('/auth/2fa/verify', $bodies('recovery_code', $this->factors[OPS]['recovery'][0])))->toBe([200, 422, 422]);

    // One app code, three challenges.
    Cache::flush(); // the login limit is 5 a minute
    expect(($this->together)('/auth/2fa/verify', $bodies('code', totpAt(($this->secret)(), 1))))->toBe([200, 422, 422])
        ->and(PlatformAccessToken::query()->count())->toBe($tokens + 2);

    // One challenge, two different valid recovery codes.
    Cache::flush(); // the login limit is 5 a minute
    $challenge = ($this->challenge)(OPS, 'verify');
    expect(($this->together)('/auth/2fa/verify', array_map(fn ($i) => ['challenge' => $challenge, 'recovery_code' => $this->factors[OPS]['recovery'][$i]], [1, 2])))
        ->toBe([200, 401])->and(PlatformAccessToken::query()->count())->toBe($tokens + 3)
        ->and(($this->control)('platform_recovery_codes')->whereNull('used_at')->count())->toBe(8);
});

it('lets only one of two parallel enrolments win', function () {
    ($this->createOperator)(OPS);
    $bodies = array_map(function () {
        $challenge = ($this->challenge)(OPS, 'enroll');
        $secret = ($this->p)(null, 'POST', '/auth/2fa/enroll', ['challenge' => $challenge])->assertOk()->json('data.secret');

        return ['challenge' => $challenge, 'code' => totpAt($secret)];
    }, [1, 2]);
    expect(($this->together)('/auth/2fa/confirm', $bodies))->toBe([200, 401])
        ->and(($this->control)('platform_two_factor')->count())->toBe(1)->and(($this->control)('platform_recovery_codes')->count())->toBe(10);
});

it('refuses an expired challenge and a challenge of an operator who was disabled or got a new password', function () {
    ($this->operator)(OPS);
    $challenge = ($this->challenge)(OPS, 'verify');
    $this->travel(301)->seconds();
    ($this->verify)($challenge, totpAt(($this->secret)()))->assertStatus(401)->assertJsonPath('error.code', 'challenge_invalid');

    $challenge = ($this->challenge)(OPS, 'verify');
    PlatformUser::query()->where('email', OPS)->update(['status' => 'disabled']);
    ($this->verify)($challenge, totpAt(($this->secret)()))->assertStatus(401)->assertJsonPath('error.code', 'challenge_invalid');
    expect(($this->audit)('platform.2fa_failed'))->toHaveCount(1)->and(($this->audit)('platform.2fa_failed')[0]['reason'])->toBe('account_disabled');
    PlatformUser::query()->where('email', OPS)->update(['status' => 'active']);
    ($this->verify)($challenge, totpAt(($this->secret)()))->assertStatus(401); // ended for good

    $challenge = ($this->challenge)(OPS, 'verify');
    ($this->createOperator)(OPS); // password reset: keeps 2FA, ends the challenge
    ($this->verify)($challenge, totpAt(($this->secret)()))->assertStatus(401);
    ($this->challenge)(OPS, 'verify');

    // The same while enrolling.
    ($this->createOperator)('new@platform.test');
    $challenge = ($this->challenge)('new@platform.test', 'enroll');
    $secret = ($this->p)(null, 'POST', '/auth/2fa/enroll', ['challenge' => $challenge])->json('data.secret');
    PlatformUser::query()->where('email', 'new@platform.test')->update(['status' => 'disabled']);
    ($this->p)(null, 'POST', '/auth/2fa/confirm', ['challenge' => $challenge, 'code' => totpAt($secret)])->assertStatus(401);
    expect(($this->control)('platform_two_factor')->count())->toBe(1);
});

it('ends a challenge after 5 wrong codes and limits the operator across challenges', function () {
    ($this->operator)(OPS); // attempt 1 of 10
    $challenge = ($this->challenge)(OPS, 'verify');
    foreach ([4, 3, 2, 1] as $left) {
        ($this->verify)($challenge, ($this->wrong)())->assertStatus(422)->assertJsonPath('error.details.attempts_left', $left);
    }
    ($this->verify)($challenge, ($this->wrong)())->assertStatus(401)->assertJsonPath('error.code', 'challenge_invalid');
    ($this->verify)($challenge, totpAt(($this->secret)(), 1))->assertStatus(401);

    $challenge = ($this->challenge)(OPS, 'verify');
    foreach (range(7, 10) as $i) {
        ($this->verify)($challenge, ($this->wrong)())->assertStatus(422);
    }
    // Eleventh: refused even with the right code, a recovery code, a new challenge or another address.
    $fresh = ($this->challenge)(OPS, 'verify');
    ($this->verify)($challenge, totpAt(($this->secret)(), 1))->assertStatus(429)->assertJsonPath('error.code', 'too_many_requests')->assertHeader('Retry-After');
    ($this->verify)($fresh, totpAt(($this->secret)(), 1))->assertStatus(429);
    ($this->verify)($fresh, $this->factors[OPS]['recovery'][0], 'recovery_code')->assertStatus(429);
    $this->json('POST', '/api/v1/platform/auth/2fa/verify', ['challenge' => $fresh, 'code' => totpAt(($this->secret)(), 1)], ['REMOTE_ADDR' => '10.9.9.9'])->assertStatus(429);

    $failed = ($this->audit)('platform.2fa_failed');
    expect($failed)->toHaveCount(10) // 9 wrong codes and one row for the whole throttled window
        ->and(end($failed))->toEqual(['user_id' => null, 'entity_id' => ($this->userId)(), 'ip' => '127.0.0.1', 'reason' => 'throttled', 'limit' => 'operator'])
        ->and($failed[0])->toEqual(['user_id' => null, 'entity_id' => ($this->userId)(), 'ip' => '127.0.0.1', 'stage' => 'verify', 'reason' => 'wrong_code']);

    // Another operator is not affected, and the window ends.
    ($this->operator)('other@platform.test');
    $this->travel(901)->seconds();
    ($this->verify)(($this->challenge)(OPS, 'verify'), totpAt(($this->secret)()))->assertOk();
});

it('stops an operator at 50 attempts a day', function () {
    ($this->operator)(OPS); // attempt 1
    for ($n = 1; $n < 50;) {
        $this->travel(901)->seconds();
        $challenges = [($this->challenge)(OPS, 'verify'), ($this->challenge)(OPS, 'verify')];
        for ($i = 0; $i < 10 && $n < 50; $i++, $n++) {
            expect(($this->verify)($challenges[intdiv($i, 5)], ($this->wrong)())->status())->toBeIn([422, 401]);
        }
    }
    $this->travel(901)->seconds();
    ($this->verify)(($this->challenge)(OPS, 'verify'), totpAt(($this->secret)()))->assertStatus(429);
    $this->travel(1)->days();
    ($this->verify)(($this->challenge)(OPS, 'verify'), totpAt(($this->secret)()))->assertOk();
});

it('limits one address that guesses challenges, with one audit row', function () {
    foreach (range(1, 30) as $i) {
        ($this->verify)(bin2hex(random_bytes(32)), '123456')->assertStatus(401);
    }
    foreach (range(1, 5) as $i) {
        ($this->verify)(bin2hex(random_bytes(32)), '123456')->assertStatus(429)->assertHeader('Retry-After');
    }
    expect(($this->audit)('platform.2fa_failed'))->toEqual([['user_id' => null, 'entity_id' => null, 'ip' => '127.0.0.1', 'reason' => 'throttled', 'limit' => 'ip']]);
});

it('rejects malformed input without using up an attempt', function () {
    ($this->operator)(OPS);
    $challenge = ($this->challenge)(OPS, 'verify');
    foreach ([[], ['code' => '12345'], ['code' => 123456], ['code' => ['1']], ['code' => "12345\u{0661}"], ['recovery_code' => ['x']],
        ['code' => '123456', 'recovery_code' => 'abcd']] as $body) {
        ($this->p)(null, 'POST', '/auth/2fa/verify', ['challenge' => $challenge] + $body)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    }
    ($this->p)(null, 'POST', '/auth/2fa/verify', ['challenge' => ['x'], 'code' => '123456'])->assertStatus(422);
    ($this->verify)($challenge, ($this->wrong)())->assertStatus(422)->assertJsonPath('error.details.attempts_left', 4);
});

it('replaces the recovery codes only with the password and a current code', function () {
    $token = ($this->operator)(OPS);
    $old = $this->factors[OPS]['recovery'];
    $try = fn (array $body, ?string $as = null) => ($this->p)($as ?? $token, 'POST', '/auth/2fa/recovery-codes', $body);
    $code = totpAt(($this->secret)(), 1);

    ($this->p)(null, 'POST', '/auth/2fa/recovery-codes', ['password' => $this->ppw, 'code' => $code])->assertStatus(401);
    $try(['password' => $this->ppw])->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    $a = $try(['password' => 'Wrong-Password-1', 'code' => $code])->assertStatus(422)->assertJsonPath('error.code', 'confirmation_failed');
    $b = $try(['password' => $this->ppw, 'code' => totpAt(($this->secret)())])->assertStatus(422); // used at enrolment
    expect($a->json('error'))->toBe($b->json('error'))->and($a->json('message'))->toBe($b->json('message'));

    $new = $try(['password' => $this->ppw, 'code' => $code])->assertOk()->json('data.recovery_codes');
    expect($new)->toHaveCount(10)->and(array_intersect($new, $old))->toBe([]);
    $try(['password' => $this->ppw, 'code' => $code])->assertStatus(422); // replay
    ($this->p)($token, 'GET', '/auth/me')->assertOk();
    ($this->verify)(($this->challenge)(OPS, 'verify'), $old[0], 'recovery_code')->assertStatus(422);
    ($this->verify)(($this->challenge)(OPS, 'verify'), $new[0], 'recovery_code')->assertOk();

    expect(($this->audit)('platform.2fa_recovery_regenerated'))->toHaveCount(1)
        ->and(array_column(array_slice(($this->audit)('platform.2fa_failed'), 0, 3), 'reason'))->toBe(['wrong_password', 'wrong_code', 'wrong_code'])
        ->and(($this->audit)('platform.2fa_failed')[0])->toMatchArray(['user_id' => ($this->userId)(), 'stage' => 'recovery_codes']);
});

it('resets a lost device: sessions and challenges end, the limit is lifted and the operator enrols again', function () {
    $token = ($this->operator)(OPS);
    $other = ($this->operator)('other@platform.test');
    $challenge = ($this->challenge)(OPS, 'verify');
    $extra = ($this->challenge)(OPS, 'verify');
    foreach (range(1, 9) as $i) {
        ($this->verify)($i <= 5 ? $extra : $challenge, ($this->wrong)());
    }
    ($this->verify)($challenge, totpAt(($this->secret)(), 1))->assertStatus(429);

    $this->artisan('rms:platform:2fa-reset', ['email' => 'OPS@platform.test'])->assertExitCode(0);
    ($this->p)($token, 'GET', '/auth/me')->assertStatus(401);
    ($this->p)($other, 'GET', '/auth/me')->assertOk();
    ($this->verify)($challenge, totpAt(($this->secret)(), 1))->assertStatus(401);
    expect(($this->control)('platform_recovery_codes')->where('user_id', ($this->userId)())->count())->toBe(0)
        ->and(($this->audit)('platform.2fa_reset'))->toEqual([['user_id' => null, 'entity_id' => ($this->userId)(), 'via' => 'console', 'was_enabled' => true, 'sessions_ended' => 1]]);

    $old = ($this->secret)();
    unset($this->factors[OPS]);
    ($this->p)(($this->signIn)(OPS), 'GET', '/auth/me')->assertOk();
    expect(($this->secret)())->not->toBe($old);

    $this->artisan('rms:platform:2fa-reset', ['email' => 'ghost@platform.test'])->assertExitCode(1);
});

it('refuses tokens issued before 2FA', function () {
    $token = ($this->operator)(OPS);
    PlatformAccessToken::query()->update(['two_factor_at' => null]);
    foreach (['/auth/me', '/tenants', '/audit', '/backups'] as $uri) {
        ($this->p)($token, 'GET', $uri)->assertStatus(401);
    }
});

it('stores the key encrypted and the rest hashed, and logs or audits none of it', function () {
    $logged = [];
    Log::listen(function ($m) use (&$logged) {
        $logged[] = $m->message.json_encode($m->context);
    });
    $token = ($this->operator)(OPS);
    $challenge = ($this->challenge)(OPS, 'verify');
    $wrong = ($this->wrong)();
    ($this->verify)($challenge, $wrong);
    ($this->verify)($challenge, 'typed-recovery-code', 'recovery_code');
    ($this->p)($token, 'POST', '/auth/2fa/recovery-codes', ['password' => 'Typed-Password-1', 'code' => $wrong]);
    ($this->verify)($challenge, $this->factors[OPS]['recovery'][0], 'recovery_code')->assertOk();
    ($this->challenge)(OPS, 'verify');

    $tables = ['platform_two_factor', 'platform_recovery_codes', 'platform_login_challenges', 'platform_access_tokens', 'platform_audit_logs'];
    $stored = implode('', array_map(fn ($x) => ($this->control)($x)->get()->toJson(), $tables)).implode('', $logged);
    $audit = json_encode(array_map(fn ($r) => $r->metadata, ($this->control)('platform_audit_logs')->get()->all()));
    expect($stored)->not->toContain(($this->secret)())->not->toContain($challenge)->not->toContain('otpauth')
        ->not->toContain($this->factors[OPS]['recovery'][0])->not->toContain('typed-recovery-code')->not->toContain('Typed-Password-1')
        ->and($audit)->not->toContain($wrong)
        ->and(decrypt(($this->control)('platform_two_factor')->value('secret_encrypted'), false))->toBe(($this->secret)());

    // A failure in the middle answers without details.
    ($this->control)('platform_two_factor')->update(['secret_encrypted' => 'broken']);
    $res = ($this->verify)(($this->challenge)(OPS, 'verify'), totpAt(($this->secret)(), 1))->assertStatus(500);
    expect($res->json('error'))->toBe(['code' => 'server_error'])->and(implode('', $logged))->not->toContain(($this->secret)());
});

it('purges expired challenges with the expired tokens', function () {
    ($this->operator)(OPS);
    ($this->challenge)(OPS, 'verify');
    $this->travel(6)->minutes();
    ($this->challenge)(OPS, 'verify');
    $this->artisan('rms:platform:tokens:purge')->expectsOutput('0 purged')->assertExitCode(0);
    expect(LoginChallenge::query()->count())->toBe(1);
});

it('still works in a restored control database', function () {
    backupSetup($this);
    $token = ($this->operator)(OPS);
    $challenge = ($this->challenge)(OPS, 'verify');
    [$exit, $out] = ($this->cmd)('rms:backup:run', ['--control' => true]);
    expect($exit)->toBe(0, $out);
    DB::connection('provisioner')->unprepared('CREATE DATABASE rms_test_new_control TEMPLATE template0');
    [$exit, $out] = ($this->cmd)('rms:restore:control', ['file' => ($this->newest)(null), '--database' => 'rms_test_new_control', '--private-key' => $this->keyFile]);
    expect($exit)->toBe(0, $out);
    config(['database.connections.control.database' => 'rms_test_new_control']);
    DB::purge('control');

    ($this->p)($token, 'GET', '/auth/me')->assertStatus(401);
    ($this->verify)($challenge, totpAt(($this->secret)(), 1))->assertStatus(401);
    ($this->verify)(($this->challenge)(OPS, 'verify'), totpAt(($this->secret)()))->assertStatus(422); // used before the backup
    ($this->verify)(($this->challenge)(OPS, 'verify'), totpAt(($this->secret)(), 1))->assertOk();
    ($this->p)(($this->signIn)(OPS), 'GET', '/auth/me')->assertOk()->assertJsonPath('data.two_factor.recovery_codes_left', 9);
})->after(fn () => File::deleteDirectory($this->tmp));
