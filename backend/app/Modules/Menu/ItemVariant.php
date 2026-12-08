<?php

namespace App\Modules\Menu;

use App\Core\Tenant\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ItemVariant extends TenantModel
{
    protected $fillable = ['menu_item_id', 'name', 'base_price', 'sort_order', 'is_active'];

    protected $casts = ['base_price' => 'decimal:2', 'sort_order' => 'integer', 'is_active' => 'boolean'];

    protected $hidden = ['created_at', 'updated_at'];

    public function item(): BelongsTo
    {
        return $this->belongsTo(MenuItem::class, 'menu_item_id');
    }
}
