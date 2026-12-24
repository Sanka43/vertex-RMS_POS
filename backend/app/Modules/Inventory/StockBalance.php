<?php

namespace App\Modules\Inventory;

use App\Core\Tenant\TenantModel;

/** Projection of stock_movements per (item, location). Change only after SELECT … FOR UPDATE, in the movement's transaction. */
class StockBalance extends TenantModel
{
    protected $primaryKey = null;

    public $incrementing = false;

    const CREATED_AT = null;

    protected $fillable = ['inventory_item_id', 'branch_id', 'location_id', 'business_id', 'quantity_on_hand'];

    protected $casts = ['quantity_on_hand' => 'decimal:3'];

    public function uniqueIds(): array
    {
        return [];
    }
}
