<?php

namespace App\Modules\Inventory;

use App\Core\Tenant\TenantModel;

/** Menu item → stock item, same for every branch and variant. Composite key: replace links with query builder deletes/inserts. */
class MenuItemStockLink extends TenantModel
{
    protected $primaryKey = null;

    public $incrementing = false;

    protected $fillable = ['menu_item_id', 'inventory_item_id', 'business_id', 'quantity_per_sale'];

    protected $casts = ['quantity_per_sale' => 'decimal:3'];

    public function uniqueIds(): array
    {
        return [];
    }
}
