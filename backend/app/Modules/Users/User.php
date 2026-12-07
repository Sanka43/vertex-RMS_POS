<?php

namespace App\Modules\Users;

use App\Core\Tenant\TenantModel;
use Illuminate\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Laravel\Sanctum\HasApiTokens;

class User extends TenantModel implements AuthenticatableContract
{
    use Authenticatable, HasApiTokens;

    // Trait properties can't be redeclared with other defaults, so override the getters.
    public function getAuthPasswordName(): string
    {
        return 'password_hash';
    }

    /** Token-only auth: no remember-me column. */
    public function getRememberTokenName(): string
    {
        return '';
    }

    protected $fillable = ['name', 'email', 'phone', 'password_hash', 'status'];

    protected $hidden = ['password_hash'];

    protected $casts = ['password_hash' => 'hashed'];

    /** Emails are stored lowercase; the unique index is on LOWER(email). */
    protected function email(): Attribute
    {
        return Attribute::make(set: fn (?string $value) => $value === null ? null : mb_strtolower($value));
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(RoleAssignment::class);
    }
}
