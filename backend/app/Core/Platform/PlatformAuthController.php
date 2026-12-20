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
    private const TOKEN_HOURS = 8;

    /** bcrypt of a throwaway string, so unknown emails cost one real check (same as tenant AuthController). */
    private const DUMMY_HASH = '$2y$12$1fPWGBOjqhYVtzAblUNHhuiMEnHYgspVTgzSmGpaFV2SfzmihSeae';

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:200'],
        ]);
        $user = PlatformUser::query()->where('email', Str::lower($data['email']))->first();

        $valid = Hash::check($data['password'], $user?->password_hash ?? self::DUMMY_HASH) && $user?->status === 'active';

        if (! $valid) {
            return ApiResponse::error('invalid_credentials', 'The email or password is not correct.', 401);
        }

        [$token, $plain] = $user->issueToken('platform-web', self::TOKEN_HOURS);
        PlatformAudit::record($user, 'platform.login', 'platform_user', $user->id, ['ip' => $request->ip()]);

        return ApiResponse::ok(['token' => $plain, 'expires_at' => $token->expires_at], 'Signed in');
    }

    public function me(Request $request): JsonResponse
    {
        /** @var PlatformUser $user */
        $user = $request->user('platform');

        return ApiResponse::ok([
            'user' => $user->only(['id', 'name', 'email']),
            'roles' => $user->roleNames(),
            'permissions' => $user->permissionCodes(),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user('platform')->currentToken?->delete();

        return ApiResponse::ok(message: 'Signed out');
    }
}
