<?php

namespace App\Core\Platform;

use App\Core\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/** Platform operator login, docs/m8-spec.md "Endpoints (platform)". */
class PlatformAuthController
{
    public const TOKEN_HOURS = 8;

    /** bcrypt of a throwaway string, so unknown emails cost one real check (same as tenant AuthController). */
    private const DUMMY_HASH = '$2y$12$1fPWGBOjqhYVtzAblUNHhuiMEnHYgspVTgzSmGpaFV2SfzmihSeae';

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:200'],
        ]);
        $user = PlatformUser::query()->where('email', Str::lower($data['email']))->first();

        $passwordOk = Hash::check($data['password'], $user?->password_hash ?? self::DUMMY_HASH);

        if (! $passwordOk || $user?->status !== 'active') {
            PlatformAudit::loginFailed($request, match (true) {
                $user === null => 'unknown_email',
                ! $passwordOk => 'wrong_password',
                default => 'account_disabled',
            }, $user);

            return ApiResponse::error('invalid_credentials', 'The email or password is not correct.', 401);
        }

        // Never a token: the second step is PlatformTwoFactorController (docs/m9-2fa.md).
        return ApiResponse::ok(TwoFactor::challenge($user), 'Password accepted');
    }

    public function me(Request $request): JsonResponse
    {
        /** @var PlatformUser $user */
        $user = $request->user('platform');

        return ApiResponse::ok([
            'user' => $user->only(['id', 'name', 'email']),
            'roles' => $user->roleNames(),
            'permissions' => $user->permissionCodes(),
            'two_factor' => ['recovery_codes_left' => TwoFactor::recoveryCodesLeft($user->id)],
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user('platform')->currentToken?->delete();

        return ApiResponse::ok(message: 'Signed out');
    }
}
