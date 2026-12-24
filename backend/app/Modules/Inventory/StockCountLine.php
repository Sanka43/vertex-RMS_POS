<?php

namespace App\Modules\Inventory;

use App\Core\Tenant\TenantModel;

/** system_qty is the base-unit balance when the count started; counted_qty is base unit, counted_quantity as entered. */
class StockCountLine extends TenantModel
{
    protected $fillable = ['count_id', 'inventory_item_id', 'system_qty', 'counted_quantity', 'unit_id', 'counted_qty', 'variance'];

    protected $casts = ['system_qty' => 'decimal:3', 'counted_quantity' => 'decimal:3', 'counted_qty' => 'decimal:3', 'variance' => 'decimal:3'];
}
