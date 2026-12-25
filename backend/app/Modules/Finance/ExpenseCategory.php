<?php

namespace App\Modules\Finance;

use App\Core\Tenant\TenantModel;

/** Expense category (docs/m12-spec.md §c). */
class ExpenseCategory extends TenantModel
{
    protected $guarded = ['id'];

    protected $casts = ['active' => 'boolean'];
}
