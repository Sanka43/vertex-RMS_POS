<?php

namespace App\Modules\Inventory;

use App\Core\Tenant\TenantModel;

/** Purchase order: draft → submitted → approved → partially_received → received; cancelled (spec App. A, M11 decision 8). */
class PurchaseOrder extends TenantModel
{
    protected $fillable = ['business_id', 'branch_id', 'location_id', 'supplier_id', 'po_number', 'order_date', 'expected_date', 'status', 'note', 'subtotal', 'tax_total', 'total', 'created_by', 'submitted_by', 'submitted_at', 'approved_by', 'approved_at', 'rejection_note', 'cancelled_at'];
}
