<?php

namespace App\Modules\Finance;

use App\Core\Tenant\TenantModel;

/** Account mapping key to account code, decision 13 (docs/m12-spec.md §c). */
class AccountMapping extends TenantModel
{
    protected $guarded = ['id'];
}
