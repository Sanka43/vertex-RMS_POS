<?php

namespace App\Modules\Customers;

use App\Core\Tenant\TenantModel;

/** Saved filter rules, evaluated on read (docs/m12-spec.md decision 4). */
class CustomerSegment extends TenantModel
{
    protected $fillable = ['business_id', 'name', 'rules', 'promotion_id', 'created_by'];

    protected $casts = ['rules' => 'array'];
}
