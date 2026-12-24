<?php

namespace App\Modules\Inventory;

use App\Core\Tenant\TenantModel;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Posted wastage (docs/m11-spec.md §a); append-only. */
class WastageRecord extends TenantModel
{
    use AppendOnly;

    public const REASONS = ['expired', 'spoiled', 'prep_loss', 'dropped', 'other'];

    const UPDATED_AT = null;

    protected $fillable = ['business_id', 'branch_id', 'location_id', 'wastage_number', 'reason', 'note', 'created_by'];

    public function items(): HasMany
    {
        return $this->hasMany(WastageItem::class, 'wastage_id');
    }
}
