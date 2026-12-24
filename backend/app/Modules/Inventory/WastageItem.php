<?php

namespace App\Modules\Inventory;

use App\Core\Tenant\TenantModel;

class WastageItem extends TenantModel
{
    use AppendOnly;

    const UPDATED_AT = null;

    protected $fillable = ['wastage_id', 'inventory_item_id', 'quantity', 'unit_id', 'base_quantity'];

    protected $casts = ['quantity' => 'decimal:3', 'base_quantity' => 'decimal:3'];
}
