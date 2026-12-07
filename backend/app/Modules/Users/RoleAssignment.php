<?php

namespace App\Modules\Users;

use App\Core\Tenant\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RoleAssignment extends TenantModel
{
    protected $table = 'user_roles';

    protected $fillable = ['role_id', 'business_id', 'branch_id'];

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }
}
