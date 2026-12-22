<?php

namespace App\Modules\Pos;

use App\Core\Tenant\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Append-only (D23). */
class Refund extends TenantModel
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $casts = ['amount' => 'decimal:2', 'refunded_at' => 'datetime'];

    public function lines(): HasMany
    {
        return $this->hasMany(RefundLine::class)->orderBy('created_at')->orderBy('id');
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }
}
