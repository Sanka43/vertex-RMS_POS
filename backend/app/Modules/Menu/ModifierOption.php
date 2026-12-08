<?php

namespace App\Modules\Menu;

use App\Core\Tenant\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ModifierOption extends TenantModel
{
    protected $fillable = ['modifier_group_id', 'name', 'price_delta', 'sort_order', 'is_active'];

    protected $casts = ['price_delta' => 'decimal:2', 'sort_order' => 'integer', 'is_active' => 'boolean'];

    protected $hidden = ['created_at', 'updated_at'];

    public function group(): BelongsTo
    {
        return $this->belongsTo(ModifierGroup::class, 'modifier_group_id');
    }
}
