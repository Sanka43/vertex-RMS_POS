<?php

namespace App\Modules\Kiosk;

use App\Core\Tenant\TenantModel;

/** One row per branch (docs/m13-spec.md §c decision 4). Missing row = defaults. */
class KioskSettings extends TenantModel
{
    public const SEND_TO_KITCHEN = ['on_payment', 'on_place'];

    public const DEFAULTS = ['send_to_kitchen' => 'on_payment', 'unpaid_timeout_min' => 30];

    protected $table = 'kiosk_settings';

    protected $primaryKey = 'branch_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['branch_id', 'business_id', 'send_to_kitchen', 'unpaid_timeout_min', 'updated_by'];

    protected $casts = ['unpaid_timeout_min' => 'integer'];

    public function uniqueIds(): array
    {
        return [];
    }
}
