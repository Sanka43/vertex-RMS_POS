<?php

namespace App\Modules\Finance;

use App\Core\Tenant\TenantModel;

/** Append-only petty cash ledger per branch, decision 11 (docs/m12-spec.md §c). */
class PettyCashMovement extends TenantModel
{
    protected $guarded = ['id'];

    public const UPDATED_AT = null;

    protected $casts = ['business_date' => 'date:Y-m-d', 'created_at' => 'datetime'];
}
