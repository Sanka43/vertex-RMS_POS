<?php

namespace App\Modules\Inventory;

use App\Core\Tenant\TenantModel;

/** Per-branch low-stock threshold; composite key (inventory_item_id, branch_id): write with query builder upserts. */
class InventoryItemBranchSetting extends TenantModel
{
    protected $primaryKey = null;

    public $incrementing = false;

    protected $fillable = ['inventory_item_id', 'branch_id', 'business_id', 'reorder_level', 'reorder_quantity'];

    protected $casts = ['reorder_level' => 'decimal:3', 'reorder_quantity' => 'decimal:3'];

    public function uniqueIds(): array
    {
        return [];
    }
}
