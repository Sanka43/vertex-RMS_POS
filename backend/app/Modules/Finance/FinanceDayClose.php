<?php

namespace App\Modules\Finance;

use App\Core\Tenant\TenantModel;

/** Day close per branch, decision 14 (docs/m12-spec.md §c). */
class FinanceDayClose extends TenantModel
{
    protected $guarded = ['id'];

    public $timestamps = false;

    protected $casts = ['business_date' => 'date:Y-m-d', 'closed_at' => 'datetime', 'reopened_at' => 'datetime'];
}
