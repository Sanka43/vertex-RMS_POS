<?php

namespace App\Modules\Business;

use App\Core\Tenant\TenantModel;

class Business extends TenantModel
{
    protected $fillable = ['name', 'legal_name', 'business_code', 'registration_number', 'country_code', 'base_currency', 'timezone', 'status'];
}
