<?php

namespace App\Modules\Inventory;

use App\Core\Tenant\TenantModel;

/** Idempotency guard: one row per order whose sale was deducted. */
class InventorySaleApplication extends TenantModel
{
    protected $primaryKey = 'order_id';

    public $timestamps = false;

    protected $fillable = ['order_id', 'branch_id', 'applied_at', 'reversed_at'];

    protected $casts = ['applied_at' => 'datetime', 'reversed_at' => 'datetime'];

    public function uniqueIds(): array
    {
        return [];
    }
}
