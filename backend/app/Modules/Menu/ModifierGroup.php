<?php

namespace App\Modules\Menu;

use App\Core\Tenant\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ModifierGroup extends TenantModel
{
    protected $fillable = ['business_id', 'name', 'min_select', 'max_select'];

    protected $casts = ['min_select' => 'integer', 'max_select' => 'integer', 'archived_at' => 'datetime'];

    public function options(): HasMany
    {
        return $this->hasMany(ModifierOption::class)->orderBy('sort_order')->orderBy('name');
    }

    public function items(): BelongsToMany
    {
        return $this->belongsToMany(MenuItem::class, 'menu_item_modifier_groups');
    }
}
