<?php

namespace App\Modules\Pos;

use App\Core\Tenant\TenantModel;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Branch-level cash drawer (docs/m10-spec.md §1). */
class CashDrawer extends TenantModel
{
    protected $guarded = ['id'];

    protected $casts = ['active' => 'boolean'];

    public function shifts(): HasMany
    {
        return $this->hasMany(Shift::class);
    }
}
