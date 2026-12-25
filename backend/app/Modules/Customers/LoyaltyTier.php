<?php

namespace App\Modules\Customers;

use App\Core\Tenant\TenantModel;

/** Tier by rolling 12-month spend; multiplier applies on earn (docs/m12-spec.md decision 2). */
class LoyaltyTier extends TenantModel
{
    protected $fillable = ['business_id', 'loyalty_program_id', 'name', 'min_spend', 'multiplier'];
}
