<?php

namespace App\Modules\Pos;

use App\Core\Tenant\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One user's shift on one cash drawer (docs/m10-spec.md §1). The DB allows one open shift per drawer and
 * per user, refuses any change once closed, and checks variance = counted_cash - expected_cash.
 */
class Shift extends TenantModel
{
    public const OPEN = 'open';

    public const CLOSED = 'closed';

    protected $guarded = ['id'];

    protected $casts = [
        'opening_float' => 'decimal:2', 'expected_cash' => 'decimal:2', 'counted_cash' => 'decimal:2', 'variance' => 'decimal:2',
        'opened_at' => 'datetime', 'closed_at' => 'datetime',
    ];

    public function drawer(): BelongsTo
    {
        return $this->belongsTo(CashDrawer::class, 'cash_drawer_id');
    }

    public function movements(): HasMany
    {
        return $this->hasMany(CashMovement::class)->orderBy('created_at')->orderBy('id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class);
    }
}
