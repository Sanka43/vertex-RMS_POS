<?php

namespace App\Modules\Kiosk;

use App\Core\Tenant\TenantModel;
use App\Modules\Pos\Order;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A POS order placed at a kiosk (docs/m13-spec.md §c decision 3). Idempotent on (kiosk_id, idempotency_key). */
class KioskOrder extends TenantModel
{
    protected $fillable = ['business_id', 'branch_id', 'kiosk_id', 'order_id', 'dining', 'customer_first_name', 'idempotency_key', 'kitchen_sent_at'];

    protected $casts = ['kitchen_sent_at' => 'datetime'];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
