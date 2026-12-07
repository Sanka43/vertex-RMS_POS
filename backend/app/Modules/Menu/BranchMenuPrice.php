<?php

namespace App\Modules\Menu;

use App\Core\Tenant\TenantModel;

class BranchMenuPrice extends TenantModel
{
    protected $fillable = ['branch_id', 'item_variant_id', 'price', 'is_available'];

    protected $casts = ['price' => 'decimal:2', 'is_available' => 'boolean'];
}
