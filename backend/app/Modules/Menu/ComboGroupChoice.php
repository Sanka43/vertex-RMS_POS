<?php

namespace App\Modules\Menu;

use App\Core\Tenant\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ComboGroupChoice extends TenantModel
{
    protected $fillable = ['combo_group_id', 'item_variant_id', 'price_delta', 'is_default', 'sort_order'];

    protected $casts = ['price_delta' => 'decimal:2', 'is_default' => 'boolean', 'sort_order' => 'integer'];

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ItemVariant::class, 'item_variant_id');
    }
}
