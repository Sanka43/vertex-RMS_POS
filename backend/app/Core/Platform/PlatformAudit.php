<?php

namespace App\Core\Platform;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** One platform_audit_logs row per mutating platform call (docs/m8-spec.md, platform side). */
class PlatformAudit
{
    public static function record(?PlatformUser $user, string $action, string $entityType, ?string $entityId, array $metadata = []): void
    {
        DB::connection('control')->table('platform_audit_logs')->insert([
            'id' => (string) Str::uuid7(),
            'user_id' => $user?->id,
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'metadata' => json_encode($metadata),
            'created_at' => now(),
        ]);
    }

    /**
     * A refused operator login (docs/m9-spec.md "Open M8 security items"). Nobody is signed in, so the account is the
     * entity, not the actor. People type passwords into the email box, so an unknown email is stored only as a keyed hash.
     *
     * @param  'unknown_email'|'wrong_password'|'account_disabled'|'throttled'  $reason
     */
    public static function loginFailed(Request $request, string $reason, ?PlatformUser $user, array $extra = []): void
    {
        $email = $request->input('email');
        self::record(null, 'platform.login_failed', 'platform_user', $user?->id, ['ip' => $request->ip(), 'reason' => $reason] + $extra
            + ($user || ! is_string($email) ? [] : ['email_hash' => hash_hmac('sha256', 'platform-login|'.Str::lower(trim($email)), (string) config('app.key'))]));
    }

    /** One row per limit and window, however many attempts are refused, so the table cannot be flooded. */
    public static function loginThrottled(Request $request, string $limit, int $secondsLeft): void
    {
        $email = $request->input('email');
        $subject = $request->ip().($limit === 'email' && is_string($email) ? '|'.Str::lower($email) : '');
        if (! self::firstInWindow("platform-login-throttled|{$limit}|".hash('sha256', $subject), $secondsLeft)) {
            return;
        }
        // Not validated yet, unlike a normal attempt: only look up something that is an email.
        $user = $limit === 'email' && is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL)
            ? PlatformUser::query()->where('email', Str::lower($email))->first() : null;
        self::loginFailed($request, 'throttled', $user, ['limit' => $limit]);
    }

    /**
     * A refused second step (docs/m9-2fa.md). At most as many rows as the code limits allow, never what was typed.
     *
     * @param  'verify'|'enroll'|'recovery_codes'  $stage
     * @param  ?PlatformUser  $actor  only when signed in
     */
    public static function twoFactorFailed(Request $request, string $stage, string $reason, string $userId, ?PlatformUser $actor = null): void
    {
        self::record($actor, 'platform.2fa_failed', 'platform_user', $userId, ['ip' => $request->ip(), 'stage' => $stage, 'reason' => $reason]);
    }

    /** One row per limit and window. Without an operator it is the address limit. */
    public static function twoFactorThrottled(Request $request, ?string $userId, int $secondsLeft): void
    {
        $limit = $userId === null ? 'ip' : 'operator';
        if (self::firstInWindow("platform-2fa-throttled|{$limit}|".($userId ?? $request->ip()), $secondsLeft)) {
            self::record(null, 'platform.2fa_failed', 'platform_user', $userId, ['ip' => $request->ip(), 'reason' => 'throttled', 'limit' => $limit]);
        }
    }

    private static function firstInWindow(string $key, int $secondsLeft): bool
    {
        return Cache::add($key, true, max(1, $secondsLeft));
    }
}
