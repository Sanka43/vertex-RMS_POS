<?php

use App\Core\Platform\Totp;

/** M8 platform helpers: operators created through rms:platform:user, requests through the platform guard. */
function platformSetup(object $t): void
{
    $t->ppw = 'Platform-Pass-123!';
    /** Per email: ['secret' => TOTP key, 'recovery' => unused recovery codes]. */
    $t->factors = new ArrayObject;
    $t->createOperator = function (string $email, string $role = 'Platform Admin') use ($t): void {
        $t->artisan('rms:platform:user', ['email' => $email, '--role' => $role])
            ->expectsQuestion('Password (min 12 characters)', $t->ppw)->assertExitCode(0);
    };
    $t->p = function (?string $token, string $method, string $uri, array $body = []) use ($t) {
        app('auth')->forgetGuards();

        return $t->json($method, "/api/v1/platform{$uri}", $body, $token === null ? [] : ['Authorization' => "Bearer {$token}"]);
    };
    /** First login step: the challenge. */
    $t->challenge = fn (string $email, string $next) => ($t->p)(null, 'POST', '/auth/login', ['email' => $email, 'password' => $t->ppw])
        ->assertOk()->assertJsonPath('data.next', $next)->assertJsonMissingPath('data.token')->json('data.challenge');
    /** Both login steps. Enrols the first time; later it spends a recovery code, so it never waits for a new TOTP step. */
    $t->signIn = function (string $email) use ($t): string {
        if ($factor = $t->factors[$email] ?? null) {
            $code = array_pop($factor['recovery']);
            $t->factors[$email] = $factor;

            return ($t->p)(null, 'POST', '/auth/2fa/verify', ['challenge' => ($t->challenge)($email, 'verify'), 'recovery_code' => $code])
                ->assertOk()->json('data.token');
        }
        $challenge = ($t->challenge)($email, 'enroll');
        $secret = ($t->p)(null, 'POST', '/auth/2fa/enroll', ['challenge' => $challenge])->assertOk()->json('data.secret');
        $done = ($t->p)(null, 'POST', '/auth/2fa/confirm', ['challenge' => $challenge, 'code' => totpAt($secret)])->assertOk();
        $t->factors[$email] = ['secret' => $secret, 'recovery' => $done->json('data.recovery_codes')];

        return $done->json('data.token');
    };
    $t->operator = function (string $email, string $role = 'Platform Admin') use ($t): string {
        ($t->createOperator)($email, $role);

        return ($t->signIn)($email);
    };
}

/** The code an authenticator app shows now, or some steps of 30 seconds away. */
function totpAt(string $secret, int $steps = 0): string
{
    return Totp::code($secret, Totp::step(now()->getTimestamp()) + $steps);
}
