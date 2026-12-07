<?php

namespace App\Modules\Users;

use App\Core\Tenant\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Role extends TenantModel
{
    protected $fillable = ['name', 'description'];

    protected $casts = ['is_system' => 'boolean'];

    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class, 'role_permissions', 'role_id', 'permission_id');
    }
}
