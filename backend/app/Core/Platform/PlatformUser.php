<?php

namespace App\Core\Platform;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\DB;

/**
 * Platform operator in the control DB (docs/m8-spec.md decision 9). Authenticated only by the `platform` guard.
 *
 * @property string $id
 * @property string $name
 * @property string $email
 * @property string $status
 */
class PlatformUser extends Authenticatable
{
    use HasUuids;

    protected $connection = 'control';

    protected $table = 'platform_users';

    protected $fillable = ['name', 'email', 'password_hash', 'status'];

    protected $hidden = ['password_hash'];

    public ?PlatformAccessToken $currentToken = null;

    /** @return list<string> role names */
    public function roleNames(): array
    {
        return DB::connection('control')->table('platform_user_roles as ur')->join('platform_roles as r', 'r.id', '=', 'ur.role_id')
            ->where('ur.user_id', $this->id)->orderBy('r.name')->pluck('r.name')->all();
    }

    /** @return list<string> platform.* permission codes held through any role */
    public function permissionCodes(): array
    {
        return once(fn () => DB::connection('control')->table('platform_user_roles as ur')
            ->join('platform_role_permissions as rp', 'rp.role_id', '=', 'ur.role_id')
            ->join('platform_permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('ur.user_id', $this->id)->distinct()->orderBy('p.name')->pluck('p.name')->all());
    }

    public function holds(string $code): bool
    {
        return in_array($code, $this->permissionCodes(), true);
    }

    /**
     * Only after a second factor was checked (TwoFactor::redeem).
     *
     * @return array{0: PlatformAccessToken, 1: string} token row and the plain `id|secret` value (shown once)
     */
    public function issueToken(string $name, int $hours): array
    {
        $plain = bin2hex(random_bytes(20));
        $token = new PlatformAccessToken(['name' => $name, 'token' => hash('sha256', $plain), 'abilities' => ['*'], 'expires_at' => now()->addHours($hours)]);
        $token->tokenable_type = self::class;
        $token->tokenable_id = $this->id;
        $token->two_factor_at = now();
        $token->save();

        return [$token, $token->id.'|'.$plain];
    }
}
