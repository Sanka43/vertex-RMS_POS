<?php

namespace App\Modules\Menu;

use App\Core\Tenant\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MenuItem extends TenantModel
{
    protected $fillable = ['business_id', 'category_id', 'name', 'sku', 'description', 'item_type', 'is_kitchen_item', 'sort_order', 'prep_minutes'];

    protected $casts = ['is_kitchen_item' => 'boolean', 'sort_order' => 'integer', 'prep_minutes' => 'integer', 'archived_at' => 'datetime'];

    public function category(): BelongsTo
    {
        return $this->belongsTo(MenuCategory::class, 'category_id');
    }

    public function variants(): HasMany
    {
        return $this->hasMany(ItemVariant::class)->orderBy('sort_order')->orderBy('name');
    }

    public function modifierGroups(): BelongsToMany
    {
        return $this->belongsToMany(ModifierGroup::class, 'menu_item_modifier_groups')
            ->withPivot('sort_order')->orderByPivot('sort_order');
    }
}
