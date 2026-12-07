<?php

namespace App\Modules\Menu;

use App\Core\Tenant\TenantModel;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MenuCategory extends TenantModel
{
    protected $fillable = ['business_id', 'name', 'description', 'sort_order'];

    protected $casts = ['sort_order' => 'integer', 'archived_at' => 'datetime'];

    public function items(): HasMany
    {
        return $this->hasMany(MenuItem::class, 'category_id');
    }
}
