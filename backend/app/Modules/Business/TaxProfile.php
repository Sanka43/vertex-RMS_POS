<?php

namespace App\Modules\Business;

use App\Core\Tenant\TenantModel;

class TaxProfile extends TenantModel
{
    protected $table = 'branch_tax_profiles';

    protected $fillable = ['tax_name', 'rate', 'tax_type', 'is_inclusive', 'is_active'];

    protected $casts = ['rate' => 'decimal:4', 'is_inclusive' => 'boolean', 'is_active' => 'boolean'];
}
