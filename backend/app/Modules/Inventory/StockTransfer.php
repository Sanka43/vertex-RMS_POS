<?php

namespace App\Modules\Inventory;

use App\Core\Tenant\TenantModel;

/** Store↔store or branch↔branch stock transfer (docs/m11-spec.md slice d). Only status columns change; never deleted. */
class StockTransfer extends TenantModel
{
    protected $fillable = ['business_id', 'from_branch_id', 'from_location_id', 'to_branch_id', 'to_location_id', 'transfer_number', 'status', 'note',
        'total_cost', 'created_by', 'received_by', 'received_at', 'cancelled_by', 'cancelled_at'];

    protected $casts = ['total_cost' => 'decimal:2', 'received_at' => 'datetime', 'cancelled_at' => 'datetime'];
}
