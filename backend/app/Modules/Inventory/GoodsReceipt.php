<?php

namespace App\Modules\Inventory;

use App\Core\Tenant\TenantModel;

/** Goods receipt (GRN), posted at once; append-only. Stock in as purchase movements. */
class GoodsReceipt extends TenantModel
{
    use AppendOnly;

    const UPDATED_AT = null;

    protected $fillable = ['business_id', 'branch_id', 'location_id', 'supplier_id', 'purchase_order_id', 'receipt_number', 'received_date', 'supplier_reference', 'note', 'status', 'total', 'received_by'];
}
