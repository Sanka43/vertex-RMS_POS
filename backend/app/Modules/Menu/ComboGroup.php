<?php

namespace App\Modules\Menu;

use App\Core\Tenant\TenantModel;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** M10d §d4.2: one group of a combo (e.g. "Main", "Drink"); choose min_select..max_select of its choices. */
class ComboGroup extends TenantModel
{
    protected $fillable = ['business_id', 'menu_item_id', 'name', 'min_select', 'max_select', 'sort_order'];

    protected $casts = ['min_select' => 'integer', 'max_select' => 'integer', 'sort_order' => 'integer'];

    public function choices(): HasMany
    {
        return $this->hasMany(ComboGroupChoice::class)->orderBy('sort_order')->orderBy('id');
    }
}
