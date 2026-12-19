<?php

namespace App\Modules\Inventory;

use App\Core\Tenant\TenantModel;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/** A posted manual adjustment or opening stock; never deleted. */
class StockAdjustment extends TenantModel
{
    const UPDATED_AT = null;

    protected $fillable = ['business_id', 'branch_id', 'adjustment_number', 'adjustment_type', 'reason', 'status', 'created_by'];

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('stock adjustments cannot be deleted'));
    }

    public function items(): HasMany
    {
        return $this->hasMany(StockAdjustmentItem::class, 'adjustment_id');
    }
}
