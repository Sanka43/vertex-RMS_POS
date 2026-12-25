<?php

namespace App\Modules\Finance;

use App\Core\Tenant\TenantModel;

/** Reconciliation per branch, business day and method, decision 10 (docs/m12-spec.md §c). */
class PaymentReconciliation extends TenantModel
{
    protected $guarded = ['id'];

    protected $casts = ['business_date' => 'date:Y-m-d', 'reconciled_at' => 'datetime'];
}
