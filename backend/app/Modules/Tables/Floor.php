<?php

namespace App\Modules\Tables;

use App\Core\Tenant\TenantModel;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Floor extends TenantModel
{
    protected $fillable = ['branch_id', 'name', 'sort_order'];

    protected $casts = ['sort_order' => 'integer', 'archived_at' => 'datetime'];

    public function tables(): HasMany
    {
        return $this->hasMany(DiningTable::class);
    }
}
