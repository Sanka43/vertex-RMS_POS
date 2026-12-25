<?php

namespace App\Modules\Online;

use App\Core\Tenant\TenantModel;

/** One row per branch (docs/m13-spec.md decision 1). `public_slug` addresses the public store. */
class OnlineSettings extends TenantModel
{
    protected $table = 'online_order_settings';

    protected $primaryKey = 'branch_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['branch_id', 'business_id', 'public_slug', 'enabled', 'accepting_orders', 'pickup_enabled', 'delivery_enabled',
        'minimum_order', 'pickup_prep_minutes', 'delivery_minutes', 'updated_by'];

    protected $casts = ['enabled' => 'boolean', 'accepting_orders' => 'boolean', 'pickup_enabled' => 'boolean', 'delivery_enabled' => 'boolean',
        'pickup_prep_minutes' => 'integer', 'delivery_minutes' => 'integer'];

    public function uniqueIds(): array
    {
        return [];
    }
}
