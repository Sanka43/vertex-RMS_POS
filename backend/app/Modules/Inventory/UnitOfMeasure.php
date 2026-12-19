<?php

namespace App\Modules\Inventory;

use App\Core\Tenant\TenantModel;

class UnitOfMeasure extends TenantModel
{
    protected $table = 'units_of_measure';

    protected $fillable = ['business_id', 'name', 'abbreviation', 'unit_type'];
}
