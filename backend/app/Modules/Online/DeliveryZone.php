<?php

namespace App\Modules\Online;

use App\Core\Tenant\TenantModel;

/** Branch delivery zone (decision 2): archived, never deleted. */
class DeliveryZone extends TenantModel
{
    public const STATUSES = ['active', 'archived'];

    protected $fillable = ['business_id', 'branch_id', 'name', 'delivery_fee', 'minimum_order', 'boundary_description', 'status', 'sort_order'];

    protected $casts = ['sort_order' => 'integer'];
}
