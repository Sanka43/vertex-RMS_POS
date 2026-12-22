<?php

namespace App\Modules\Pos;

use App\Core\Tenant\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Payment extends TenantModel
{
    protected $guarded = ['id'];

    protected $casts = ['amount' => 'decimal:2', 'tendered' => 'decimal:2', 'change_due' => 'decimal:2', 'received_at' => 'datetime', 'voided_at' => 'datetime'];

    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }
}
