<?php

namespace App\Modules\Promotions;

use App\Core\Tenant\TenantModel;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** M10c §c3: a percent or fixed (LKR off per unit) promotion on menu items and/or categories. */
class Promotion extends TenantModel
{
    use SoftDeletes;

    protected $guarded = ['id'];

    protected $casts = [
        'value' => 'decimal:2', 'weekdays' => 'array', 'active' => 'boolean',
        'starts_at' => 'date:Y-m-d', 'ends_at' => 'date:Y-m-d',
    ];

    public function targets(): HasMany
    {
        return $this->hasMany(PromotionTarget::class);
    }
}
