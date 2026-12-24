<?php

namespace App\Modules\Inventory;

use App\Core\Tenant\TenantModel;

/** Append-only stock ledger row (spec §6.9). quantity is signed. */
class StockMovement extends TenantModel
{
    use AppendOnly;

    public const TYPES = ['sale', 'sale_reversal', 'adjustment', 'opening', 'wastage', 'count_variance', 'transfer_out', 'transfer_in', 'purchase', 'purchase_return', 'production'];

    const UPDATED_AT = null;

    protected $fillable = ['business_id', 'inventory_item_id', 'branch_id', 'location_id', 'movement_type', 'quantity', 'reference_type', 'reference_id', 'reason', 'created_by', 'unit_cost'];

    protected $casts = ['quantity' => 'decimal:3', 'unit_cost' => 'decimal:4'];
}
