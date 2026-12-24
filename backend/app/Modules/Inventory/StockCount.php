<?php

namespace App\Modules\Inventory;

use App\Core\Tenant\TenantModel;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Stock count: draft → submitted → posted | cancelled (docs/m11-spec.md §a). Never deleted. */
class StockCount extends TenantModel
{
    protected $fillable = ['business_id', 'branch_id', 'location_id', 'count_number', 'status', 'note', 'counted_by', 'submitted_at',
        'posted_by', 'posted_at', 'variance_value', 'cancelled_at'];

    protected $casts = ['submitted_at' => 'datetime', 'posted_at' => 'datetime', 'cancelled_at' => 'datetime', 'variance_value' => 'decimal:2'];

    public function lines(): HasMany
    {
        return $this->hasMany(StockCountLine::class, 'count_id');
    }
}
