<?php

namespace App\Modules\Pos;

use App\Core\Tenant\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Cash in/out on a shift. Append-only: correct with an opposite movement (docs/m10-spec.md §1 decision 3). */
class CashMovement extends TenantModel
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $casts = ['amount' => 'decimal:2', 'created_at' => 'datetime'];

    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }
}
