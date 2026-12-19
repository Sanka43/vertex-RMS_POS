<?php

namespace App\Modules\Inventory;

use App\Core\Tenant\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryCategory extends TenantModel
{
    protected $fillable = ['business_id', 'name', 'parent_id'];

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }
}
