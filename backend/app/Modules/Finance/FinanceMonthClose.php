<?php

namespace App\Modules\Finance;

use App\Core\Tenant\TenantModel;

/** Month close per business, decision 14 (docs/m12-spec.md §c). */
class FinanceMonthClose extends TenantModel
{
    protected $guarded = ['id'];

    public $timestamps = false;

    protected $casts = ['month' => 'date:Y-m-d', 'closed_at' => 'datetime', 'reopened_at' => 'datetime'];
}
