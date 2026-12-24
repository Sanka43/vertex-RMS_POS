<?php

namespace App\Modules\Inventory;

use App\Core\Tenant\TenantModel;

/** Extra unit for one stock item: 1 unit = factor_to_base × base unit (docs/m11-spec.md decision 4). */
class InventoryItemUnit extends TenantModel
{
    protected $primaryKey = null;

    public $incrementing = false;

    protected $fillable = ['inventory_item_id', 'unit_id', 'business_id', 'factor_to_base'];

    protected $casts = ['factor_to_base' => 'decimal:6'];

    public function uniqueIds(): array
    {
        return [];
    }
}
