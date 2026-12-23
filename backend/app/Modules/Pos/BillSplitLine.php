<?php

namespace App\Modules\Pos;

use App\Core\Tenant\TenantModel;

class BillSplitLine extends TenantModel
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $casts = ['total_amount' => 'decimal:2'];
}
