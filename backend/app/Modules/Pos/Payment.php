<?php

namespace App\Modules\Pos;

use App\Core\Tenant\TenantModel;

class Payment extends TenantModel
{
    protected $guarded = ['id'];

    protected $casts = ['amount' => 'decimal:2', 'tendered' => 'decimal:2', 'change_due' => 'decimal:2', 'received_at' => 'datetime', 'voided_at' => 'datetime'];
}
