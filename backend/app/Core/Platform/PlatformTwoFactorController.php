<?php

namespace App\Core\Platform;

use App\Core\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Second login step and recovery codes, docs/m9-2fa.md. */
class PlatformTwoFactorController
{
    private const CHALLENGE = ['required', 'string', 'max:100'];

    private const CODE = ['string', 'regex:/\A[0-9]{6}\z/'];

    public function enroll(Request $request): JsonResponse
    {
        $data = $request->validate(['challenge' => self::CHALLENGE]);
        $key = TwoFactor::enroll($data['challenge']);

        return $key ? self::noStore(ApiResponse::ok($key)) : self::ended();
    }

    public function confirm(Request $request): JsonResponse
    {
        return $this->redeem($request, 'enroll', $request->validate(['challenge' => self::CHALLENGE, 'code' => ['required', ...self::CODE]]));
    }

    public function verify(Request $request): JsonResponse
    {
        return $this->redeem($request, 'verify', $request->validate([
            'challenge' => self::CHALLENGE,
            'code' => ['required_without:recovery_code', 'prohibits:recovery_code', 'nullable', ...self::CODE],
            'recovery_code' => ['nullable', 'string', 'max:50'],
        ]));
    }

    public function recoveryCodes(Request $request): JsonResponse
    {
        $data = $request->validate(['password' => ['required', 'string', 'max:200'], 'code' => ['required', ...self::CODE]]);
        /** @var PlatformUser $user */
        $user = $request->user('platform');
        if ($refused = $this->limit($request, $user->id)) {
            return $refused;
        }

        $result = TwoFactor::regenerate($user, $data['password'], $data['code'], $request->ip());
        if (is_string($result)) {
            PlatformAudit::twoFactorFailed($request, 'recovery_codes', $result, $user->id, $user);

            // Not 401: the session itself is fine, and the console signs out on 401.
            return ApiResponse::error('confirmation_failed', 'The password or code is not correct, or the code was already used. Wait for the next code.', 422);
        }

        return self::noStore(ApiResponse::ok(['recovery_codes' => $result], 'New recovery codes created'));
    }

    private function redeem(Request $request, string $next, array $data): JsonResponse
    {
        if ($refused = $this->limit($request, null)) {
            return $refused;
        }
        $challenge = TwoFactor::find($data['challenge'], $next);
        if (! $challenge) {
            return self::ended();
        }
        if ($refused = $this->limit($request, $challenge->user_id)) {
            return $refused;
        }

        $result = TwoFactor::redeem($challenge, $data['code'] ?? null, $data['recovery_code'] ?? null, PlatformAuthController::TOKEN_HOURS, $request->ip());
        if ($result['reason'] === null) {
            return self::noStore(ApiResponse::ok($result['data'], 'Signed in'));
        }
        if ($result['user_id']) {
            PlatformAudit::twoFactorFailed($request, $next, $result['reason'], $result['user_id']);
        }

        return $result['attempts_left'] === 0 ? self::ended() : ApiResponse::error('code_invalid',
            'The code is not correct or was already used. Wait for the next code and try again.', 422, ['attempts_left' => $result['attempts_left']]);
    }

    /** With an operator: their limits. Without: the address limit, which also covers guessing at challenges. */
    private function limit(Request $request, ?string $userId): ?JsonResponse
    {
        $wait = $userId === null ? TwoFactor::limitIp($request->ip()) : TwoFactor::limitOperator($userId);
        if ($wait === null) {
            return null;
        }
        PlatformAudit::twoFactorThrottled($request, $userId, $wait);

        return ApiResponse::error('too_many_requests', 'Too many attempts. Try again later.', 429)->withHeaders(['Retry-After' => $wait]);
    }

    private static function ended(): JsonResponse
    {
        return ApiResponse::error('challenge_invalid', 'This sign-in has ended. Enter your password again.', 401);
    }

    private static function noStore(JsonResponse $response): JsonResponse
    {
        return $response->withHeaders(['Cache-Control' => 'no-store, private']);
    }
}
