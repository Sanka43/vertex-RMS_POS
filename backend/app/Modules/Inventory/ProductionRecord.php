<?php

namespace App\Modules\Inventory;

use App\Core\Tenant\TenantModel;

/** Posted production of a prep recipe into its output stock item (docs/m11-spec.md slice d); append-only. */
class ProductionRecord extends TenantModel
{
    use AppendOnly;

    const UPDATED_AT = null;

    protected $fillable = ['business_id', 'branch_id', 'location_id', 'production_number', 'recipe_id', 'output_item_id', 'output_quantity', 'total_cost',
        'output_unit_cost', 'note', 'created_by'];

    protected $casts = ['output_quantity' => 'decimal:3', 'total_cost' => 'decimal:2', 'output_unit_cost' => 'decimal:4'];
}
