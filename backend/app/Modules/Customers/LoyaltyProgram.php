<?php

namespace App\Modules\Customers;

use App\Core\Tenant\TenantModel;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One loyalty programme per business (docs/m12-spec.md decision 2). */
class LoyaltyProgram extends TenantModel
{
    protected $fillable = ['business_id', 'is_enabled', 'earn_per_lkr', 'point_value_lkr', 'max_redeem_percent', 'min_redeem_points'];

    protected $casts = ['is_enabled' => 'boolean', 'min_redeem_points' => 'integer'];

    public function tiers(): HasMany
    {
        return $this->hasMany(LoyaltyTier::class)->orderBy('min_spend');
    }
}
