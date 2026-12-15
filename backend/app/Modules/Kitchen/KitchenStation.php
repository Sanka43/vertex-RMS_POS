<?php

namespace App\Modules\Kitchen;

use App\Core\Tenant\TenantModel;

class KitchenStation extends TenantModel
{
    protected $guarded = ['id'];

    protected $casts = ['is_default' => 'boolean', 'sort_order' => 'integer', 'archived_at' => 'datetime'];
}
