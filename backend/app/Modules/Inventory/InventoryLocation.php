<?php

namespace App\Modules\Inventory;

use App\Core\Tenant\TenantModel;

/** A store inside a branch (docs/m11-spec.md decision 2). One default per branch; sales deduct from it. */
class InventoryLocation extends TenantModel
{
    protected $fillable = ['business_id', 'branch_id', 'name', 'is_default', 'status'];

    protected $casts = ['is_default' => 'boolean'];
}
