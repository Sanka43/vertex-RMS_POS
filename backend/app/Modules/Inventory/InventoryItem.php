<?php

namespace App\Modules\Inventory;

use App\Core\Tenant\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InventoryItem extends TenantModel
{
    protected $fillable = ['business_id', 'item_code', 'name', 'category_id', 'base_unit_id', 'minimum_stock', 'status', 'item_type', 'standard_cost'];

    public const TYPES = ['ingredient', 'raw_material', 'packaging', 'finished_product'];

    protected $casts = ['minimum_stock' => 'decimal:3', 'standard_cost' => 'decimal:4'];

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
