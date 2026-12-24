<?php

namespace App\Modules\Inventory;

use App\Core\Tenant\TenantModel;

/** Supplier return, posted at once; append-only. Stock out as purchase_return movements. */
class SupplierReturn extends TenantModel
{
    use AppendOnly;

    const UPDATED_AT = null;

    protected $fillable = ['business_id', 'branch_id', 'location_id', 'supplier_id', 'goods_receipt_id', 'return_number', 'reason', 'status', 'total', 'created_by'];
}
