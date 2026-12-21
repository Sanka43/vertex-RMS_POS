<?php

namespace App\Core\Platform;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * Second step of the operator login (docs/m9-2fa.md). Every change of an operator's 2FA state, and every code check,
 * holds a lock on their platform_users row, so parallel requests cannot use one code or recovery code twice.
 */
class TwoFactor
{
    private const ISSUER = 'Universal RMS Platform';

    private const MINUTES = ['verify' => 5, 'enroll' => 15];

    private const MAX_FAILURES = 5;

    private const RECOVERY_CODES = 10;

    /** [attempts, seconds] */
    private const OPERATOR_LIMITS = [[10, 900], [50, 86400]];

    private const IP_LIMIT = [30, 900];

    private const ENDED = ['user_id' => null, 'reason' => 'challenge_ended', 'attempts_left' => 0, 'data' => []];

    public static function enabled(string $userId): bool
    {
        return self::settings($userId)->exists();
    }

    public static function recoveryCodesLeft(string $userId): int
    {
        return self::codes($userId)->whereNull('used_at')->count();
    }

    /** @return array{challenge: string, next: string, expires_at: mixed} */
    public static function challenge(PlatformUser $user): array
    {
        $next = self::enabled($user->id) ? 'verify' : 'enroll';
        $plain = bin2hex(random_bytes(32));
        $challenge = LoginChallenge::query()->create(['user_id' => $user->id, 'token_hash' => hash('sha256', $plain), 'next' => $next,
            'expires_at' => now()->addMinutes(self::MINUTES[$next])]);

        return ['challenge' => $plain, 'next' => $next, 'expires_at' => $challenge->expires_at];
    }

    /** Live challenge for this step, or null. Not locked: locked() reads it again. */
    public static function find(#[SensitiveParameter] string $plain, string $next): ?LoginChallenge
    {
        return LoginChallenge::query()->where('token_hash', hash('sha256', $plain))->where('next', $next)->where('expires_at', '>', now())->first();
    }

    /** @return array{secret: string, otpauth_uri: string}|null null = the challenge has ended */
    public static function enroll(#[SensitiveParameter] string $plain): ?array
    {
        return self::locked(self::find($plain, 'enroll'), function (PlatformUser $user, LoginChallenge $challenge) {
            if ($user->status !== 'active' || self::enabled($user->id)) {
                $challenge->delete();

                return null;
            }
            if ($challenge->secret_encrypted === null) {
                $challenge->forceFill(['secret_encrypted' => Totp::newSecret()])->save();
            }

            return ['secret' => $challenge->secret_encrypted, 'otpauth_uri' => Totp::uri($challenge->secret_encrypted, self::ISSUER, $user->email)];
        });
    }

    /**
     * Exchange a challenge and an app code or recovery code for a token.
     * A null reason means signed in. With attempts_left 0 the challenge has ended.
     *
     * @return array{user_id: ?string, reason: ?string, attempts_left: int, data: array<string, mixed>}
     */
    public static function redeem(LoginChallenge $found, #[SensitiveParameter] ?string $code, #[SensitiveParameter] ?string $recovery, int $tokenHours, ?string $ip): array
    {
        return self::locked($found, function (PlatformUser $user, LoginChallenge $challenge) use ($code, $recovery, $tokenHours, $ip) {
            $enrolling = $challenge->next === 'enroll';
            if ($user->status !== 'active') {
                $challenge->delete();

                return ['user_id' => $user->id, 'reason' => 'account_disabled'] + self::ENDED;
            }
            // Enrolled through another challenge meanwhile, or never asked for a key.
            if (self::enabled($user->id) === $enrolling || ($enrolling && $challenge->secret_encrypted === null)) {
                return self::ENDED;
            }

            $recoveryCodes = $enrolling ? self::enable($user->id, $challenge, (string) $code) : null;
            $ok = $enrolling ? $recoveryCodes !== null
                : ($recovery !== null ? self::useRecoveryCode($user->id, $recovery) : self::useCode($user->id, (string) $code));

            if (! $ok) {
                $challenge->increment('failures');
                $left = max(0, self::MAX_FAILURES - $challenge->failures);
                if ($left === 0) {
                    $challenge->delete();
                }

                return ['user_id' => $user->id, 'reason' => $recovery !== null ? 'wrong_recovery_code' : 'wrong_code', 'attempts_left' => $left, 'data' => []];
            }

            $challenge->delete();
            [$token, $plain] = $user->issueToken('platform-web', $tokenHours);
            $left = self::recoveryCodesLeft($user->id);
            if ($enrolling) {
                PlatformAudit::record($user, 'platform.2fa_enrolled', 'platform_user', $user->id, ['ip' => $ip]);
            } elseif ($recovery !== null) {
                PlatformAudit::record($user, 'platform.2fa_recovery_used', 'platform_user', $user->id, ['ip' => $ip, 'codes_left' => $left]);
            }
            PlatformAudit::record($user, 'platform.login', 'platform_user', $user->id, ['ip' => $ip, 'method' => $recovery !== null ? 'recovery_code' : 'totp']);

            return ['user_id' => $user->id, 'reason' => null, 'attempts_left' => 0, 'data' => ['token' => $plain, 'expires_at' => $token->expires_at]
                + ($enrolling ? ['recovery_codes' => $recoveryCodes] : ['recovery_codes_left' => $left])];
        }) ?? self::ENDED;
    }

    /** @return list<string>|string the new codes, or why not */
    public static function regenerate(PlatformUser $user, #[SensitiveParameter] string $password, #[SensitiveParameter] string $code, ?string $ip): array|string
    {
        // Checked before the code, so a wrong password does not use the code up.
        if (! Hash::check($password, $user->password_hash)) {
            return 'wrong_password';
        }

        return self::forUser($user->id, function (PlatformUser $user) use ($code, $ip) {
            if (! self::useCode($user->id, $code)) {
                return 'wrong_code';
            }
            self::codes($user->id)->delete();
            $codes = self::newRecoveryCodes($user->id);
            PlatformAudit::record($user, 'platform.2fa_recovery_regenerated', 'platform_user', $user->id, ['ip' => $ip]);

            return $codes;
        });
    }

    /** Lost device: back to "must enrol", with every session and challenge ended. False = 2FA was not on. */
    public static function reset(PlatformUser $user): bool
    {
        $had = self::forUser($user->id, function (PlatformUser $user) {
            $had = self::settings($user->id)->delete() > 0;
            self::codes($user->id)->delete();
            $sessions = self::endSessions($user->id);
            PlatformAudit::record(null, 'platform.2fa_reset', 'platform_user', $user->id, ['via' => 'console', 'was_enabled' => $had, 'sessions_ended' => $sessions]);

            return $had;
        });
        foreach (self::OPERATOR_LIMITS as [, $seconds]) {
            RateLimiter::clear(self::operatorKey($user->id, $seconds));
        }

        return $had;
    }

    /** Ends every token and half-finished login of one operator. Returns how many tokens there were. */
    public static function endSessions(string $userId): int
    {
        LoginChallenge::query()->where('user_id', $userId)->delete();

        return PlatformAccessToken::query()->where('tokenable_type', PlatformUser::class)->where('tokenable_id', $userId)->delete();
    }

    /** Counts one attempt from this address. Returns the seconds to wait, or null when it may go on. */
    public static function limitIp(?string $ip): ?int
    {
        return self::hit('platform-2fa-ip|'.$ip, self::IP_LIMIT);
    }

    /** Counts one attempt on this operator, whichever challenge or session it came from. */
    public static function limitOperator(string $userId): ?int
    {
        foreach (self::OPERATOR_LIMITS as $limit) {
            if ($wait = self::hit(self::operatorKey($userId, $limit[1]), $limit)) {
                return $wait;
            }
        }

        return null;
    }

    /** Counted before it is compared, so parallel requests cannot slip through together. */
    private static function hit(string $key, array $limit): ?int
    {
        return RateLimiter::hit($key, $limit[1]) > $limit[0] ? max(1, RateLimiter::availableIn($key)) : null;
    }

    private static function operatorKey(string $userId, int $seconds): string
    {
        return "platform-2fa|{$userId}|{$seconds}";
    }

    /** @return ?list<string> the recovery codes, or null when the first code is wrong */
    private static function enable(string $userId, LoginChallenge $challenge, #[SensitiveParameter] string $code): ?array
    {
        $step = Totp::match($challenge->secret_encrypted, $code, now()->getTimestamp());
        if ($step === null) {
            return null;
        }
        self::db()->table('platform_two_factor')->insert(['user_id' => $userId, 'secret_encrypted' => Crypt::encryptString($challenge->secret_encrypted),
            'last_used_step' => $step, 'enabled_at' => now()]);
        LoginChallenge::query()->where('user_id', $userId)->delete();

        return self::newRecoveryCodes($userId);
    }

    private static function useCode(string $userId, #[SensitiveParameter] string $code): bool
    {
        $row = self::settings($userId)->first();
        $step = $row ? Totp::match(Crypt::decryptString($row->secret_encrypted), $code, now()->getTimestamp(), (int) $row->last_used_step) : null;

        return $step !== null && self::settings($userId)->where('last_used_step', '<', $step)->update(['last_used_step' => $step]) === 1;
    }

    private static function useRecoveryCode(string $userId, #[SensitiveParameter] string $code): bool
    {
        return self::codes($userId)->where('code_hash', self::recoveryHash($code))->whereNull('used_at')->update(['used_at' => now()]) === 1;
    }

    /** @return list<string> */
    private static function newRecoveryCodes(string $userId): array
    {
        $codes = [];
        while (count($codes) < self::RECOVERY_CODES) {
            $codes[] = implode('-', str_split(Str::lower(Totp::base32(random_bytes(10))), 4)); // 80 bits: a plain hash is enough
        }
        self::db()->table('platform_recovery_codes')->insert(array_map(
            fn (string $c) => ['user_id' => $userId, 'code_hash' => self::recoveryHash($c), 'created_at' => now()], $codes));

        return $codes;
    }

    private static function recoveryHash(#[SensitiveParameter] string $code): string
    {
        return hash('sha256', (string) preg_replace('/[^a-z2-7]/', '', Str::lower($code)));
    }

    /** Lock the operator, then read the challenge again: it may have been used or ended while waiting. */
    private static function locked(?LoginChallenge $found, Closure $work): ?array
    {
        return $found ? self::forUser($found->user_id, function (PlatformUser $user) use ($found, $work) {
            $challenge = LoginChallenge::query()->whereKey($found->id)->where('expires_at', '>', now())->first();

            return $challenge ? $work($user, $challenge) : null;
        }) : null;
    }

    private static function forUser(string $userId, Closure $work): mixed
    {
        return self::db()->transaction(fn () => $work(PlatformUser::query()->whereKey($userId)->lockForUpdate()->firstOrFail()));
    }

    private static function settings(string $userId): Builder
    {
        return self::db()->table('platform_two_factor')->where('user_id', $userId);
    }

    private static function codes(string $userId): Builder
    {
        return self::db()->table('platform_recovery_codes')->where('user_id', $userId);
    }

    private static function db(): Connection
    {
        return DB::connection('control');
    }
}
