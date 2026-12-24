<?php

namespace App\Modules\Inventory;

use App\Core\Tenant\TenantModel;

/** Supplier (spec §6.11), business-wide. */
class Supplier extends TenantModel
{
    protected $fillable = ['business_id', 'supplier_code', 'name', 'contact_person', 'phone', 'email', 'address', 'tax_number', 'payment_terms_days', 'notes', 'status'];
}
