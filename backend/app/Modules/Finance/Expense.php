<?php

namespace App\Modules\Finance;

use App\Core\Tenant\TenantModel;

/** Expense, decision 11 (docs/m12-spec.md §c). */
class Expense extends TenantModel
{
    protected $guarded = ['id'];

    public const STATUSES = ['pending', 'approved', 'rejected', 'void'];

    public const SOURCES = ['petty_cash', 'bank', 'card', 'drawer'];

    protected $casts = ['business_date' => 'date:Y-m-d', 'approved_at' => 'datetime', 'voided_at' => 'datetime'];
}
