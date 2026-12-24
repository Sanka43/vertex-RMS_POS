<?php

namespace App\Modules\Inventory;

use App\Core\Tenant\TenantModel;

/** Supplier invoice: unpaid → partially_paid → paid; cancelled when unpaid (spec §6.11). */
class SupplierInvoice extends TenantModel
{
    protected $fillable = ['business_id', 'branch_id', 'supplier_id', 'purchase_order_id', 'invoice_number', 'invoice_date', 'due_date', 'subtotal', 'tax_total', 'total', 'amount_paid', 'status', 'note', 'created_by', 'cancelled_at'];
}
