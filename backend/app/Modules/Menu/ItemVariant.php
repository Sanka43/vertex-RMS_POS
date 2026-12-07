<?php

namespace App\Modules\Menu;

use App\Core\Tenant\TenantModel;

class ItemVariant extends TenantModel
{
    protected $fillable = ['menu_item_id', 'name', 'base_price', 'sort_order', 'is_active'];

    protected $casts = ['base_price' => 'decimal:2', 'sort_order' => 'integer', 'is_active' => 'boolean'];

    protected $hidden = ['created_at', 'updated_at'];
}
