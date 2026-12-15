<?php

namespace App\Core\Authentication;

use App\Core\Authorization\Access;
use App\Core\Http\ApiResponse;
use App\Core\Licensing\Entitlements;
use App\Core\Tenant\TenantManager;
use App\Modules\Business\Branch;
use App\Modules\Business\Business;
use App\Modules\Users\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class AuthController
{
    private const TOKEN_HOURS = 12;

    /** bcrypt of a random throwaway string, default cost, so unknown emails cost one real check. */
    private const DUMMY_HASH = '$2y$12$1fPWGBOjqhYVtzAblUNHhuiMEnHYgspVTgzSmGpaFV2SfzmihSeae';

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:200'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ]);
        $email = Str::lower($data['email']);
        $user = User::query()->where('email', $email)->first();

        // Hash even for unknown emails so timing does not reveal which accounts exist.
        $valid = Hash::check($data['password'], $user?->password_hash ?? self::DUMMY_HASH)
            && $user?->status === 'active';

        DB::connection('tenant')->table('login_history')->insert([
            'id' => (string) Str::uuid7(),
            'user_id' => $user?->id,
            'email' => $email,
            'ip_address' => $request->ip(),
            'device_info' => Str::limit((string) $request->userAgent(), 250, ''),
            'login_status' => $valid ? 'success' : 'failed',
        ]);

        if (! $valid) {
            return ApiResponse::error('invalid_credentials', 'The email or password is not correct.', 401);
        }

        $token = $user->createToken($data['device_name'] ?? 'web', ['*'], now()->addHours(self::TOKEN_HOURS));

        return ApiResponse::ok(['token' => $token->plainTextToken, 'expires_at' => $token->accessToken->expires_at], 'Signed in');
    }

    public function me(Request $request, Access $access, TenantManager $tenants, Entitlements $entitlements): JsonResponse
    {
        $user = $request->user();

        return ApiResponse::ok([
            'user' => $user->only(['id', 'name', 'email']),
            'tenant' => ['id' => $tenants->current()->id, 'name' => $tenants->current()->name, 'slug' => $tenants->current()->slug],
            'modules' => $entitlements->for($tenants->current()),
            'permissions' => $access->grants($user)->pluck('permission_code')->unique()->sort()->values(),
            'branches' => Branch::query()->whereIn('id', $access->branchIds($user, 'branches.view'))->orderBy('name')
                ->get(['id', 'business_id', 'name', 'branch_code', 'currency']),
            'scopes' => $this->scopes($user, $access),
        ]);
    }

    /** Permission codes the M3 screens need, with where the user holds each one. */
    private const SCOPED_CODES = ['menu.view', 'menu.manage', 'tables.view', 'tables.manage'];

    /**
     * business_ids: businesses where the grant is tenant- or business-scoped (tenant lists every business).
     * branch_ids / branches: every branch the permission reaches, sorted by name.
     */
    private function scopes(User $user, Access $access): array
    {
        $grants = $access->grants($user);
        $allBusinesses = null;
        $scopes = [];

        foreach (self::SCOPED_CODES as $code) {
            $held = $grants->where('permission_code', $code);
            $businessIds = $held->contains(fn ($g) => $g->business_id === null)
                ? ($allBusinesses ??= Business::query()->orderBy('name')->pluck('id')->all())
                : $held->whereNull('branch_id')->pluck('business_id')->unique()->values()->all();
            $branches = $held->isEmpty() ? collect() : Branch::query()->whereIn('id', $access->branchIds($user, $code))
                ->orderBy('name')->get(['id', 'business_id', 'name', 'branch_code']);

            $scopes[$code] = [
                'business_ids' => array_values($businessIds),
                'branch_ids' => $branches->pluck('id')->values()->all(),
                'branches' => $branches->values()->all(),
            ];
        }

        return $scopes;
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return ApiResponse::ok(message: 'Signed out');
    }
}
