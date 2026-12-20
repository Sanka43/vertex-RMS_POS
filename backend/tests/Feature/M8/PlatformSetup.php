<?php

/** M8 platform helpers: operators created through rms:platform:user, requests through the platform guard. */
function platformSetup(object $t): void
{
    $t->ppw = 'Platform-Pass-123!';
    $t->operator = function (string $email, string $role = 'Platform Admin') use ($t): string {
        $t->artisan('rms:platform:user', ['email' => $email, '--role' => $role])
            ->expectsQuestion('Password (min 12 characters)', $t->ppw)->assertExitCode(0);
        app('auth')->forgetGuards();

        return $t->postJson('/api/v1/platform/auth/login', ['email' => $email, 'password' => $t->ppw])->assertOk()->json('data.token');
    };
    $t->p = function (string $token, string $method, string $uri, array $body = []) use ($t) {
        app('auth')->forgetGuards();

        return $t->json($method, "/api/v1/platform{$uri}", $body, ['Authorization' => "Bearer {$token}"]);
    };
}
