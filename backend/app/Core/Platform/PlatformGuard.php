<?php

namespace App\Core\Platform;

use Illuminate\Http\Request;

/**
 * `platform` guard (driver platform-token): bearer `id|secret` checked against control-DB platform_access_tokens.
 * Tenant Sanctum tokens never match here, and platform tokens never match the tenant table (docs/m8-spec.md).
 */
class PlatformGuard
{
    public function __invoke(Request $request): ?PlatformUser
    {
        $bearer = (string) $request->bearerToken();

        if (! preg_match('/^(\d{1,18})\|([0-9a-f]{40})$/', $bearer, $m)) {
            return null;
        }

        $token = PlatformAccessToken::query()->where('tokenable_type', PlatformUser::class)->find((int) $m[1]);

        // two_factor_at is empty on tokens from before 2FA.
        if (! $token?->two_factor_at || ! hash_equals($token->token, hash('sha256', $m[2])) || ($token->expires_at && $token->expires_at->isPast())) {
            return null;
        }

        $user = PlatformUser::query()->find($token->tokenable_id);

        if ($user?->status !== 'active') {
            return null;
        }

        $token->forceFill(['last_used_at' => now()])->save();
        $user->currentToken = $token;

        return $user;
    }
}
