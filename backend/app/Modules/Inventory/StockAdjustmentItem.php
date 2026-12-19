<?php

namespace App\Modules\Inventory;

use App\Core\Tenant\TenantModel;

class StockAdjustmentItem extends TenantModel
{
    use AppendOnly;

    const UPDATED_AT = null;

    protected $fillable = ['adjustment_id', 'inventory_item_id', 'quantity_before', 'quantity_after'];

    protected $casts = ['quantity_before' => 'decimal:3', 'quantity_after' => 'decimal:3'];
}
