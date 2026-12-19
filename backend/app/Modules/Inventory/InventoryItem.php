<?php

namespace App\Modules\Inventory;

use App\Core\Tenant\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InventoryItem extends TenantModel
{
    protected $fillable = ['business_id', 'item_code', 'name', 'category_id', 'base_unit_id', 'minimum_stock', 'status'];

    protected $casts = ['minimum_stock' => 'decimal:3'];

    public function unit(): BelongsTo
    {
        return $this->belongsTo(UnitOfMeasure::class, 'base_unit_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(InventoryCategory::class, 'category_id');
    }

    public function balances(): HasMany
    {
        return $this->hasMany(StockBalance::class);
    }

    public function branchSettings(): HasMany
    {
        return $this->hasMany(InventoryItemBranchSetting::class);
    }
}
