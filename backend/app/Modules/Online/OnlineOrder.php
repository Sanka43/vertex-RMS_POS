<?php

namespace App\Modules\Online;

use App\Core\Tenant\TenantModel;
use App\Modules\Pos\Order;
use App\Modules\Staff\Employee;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Online pickup/delivery order over one POS order (decisions 3–7). Status changes go through OnlineService::transition. */
class OnlineOrder extends TenantModel
{
    public const STATUSES = ['pending', 'accepted', 'preparing', 'ready', 'out_for_delivery', 'delivered', 'completed', 'rejected', 'cancelled'];

    /** Still on the staff queue. */
    public const OPEN = ['pending', 'accepted', 'preparing', 'ready', 'out_for_delivery'];

    /** Decision 5; `ready` goes on by fulfilment (see next()). */
    public const FLOW = [
        'pending' => ['accepted', 'rejected', 'cancelled'],
        'accepted' => ['preparing', 'rejected', 'cancelled'],
        'preparing' => ['ready'],
        'ready' => ['completed', 'out_for_delivery'],
        'out_for_delivery' => ['delivered'],
    ];

    /** Statuses that need a reason. */
    public const NEEDS_REASON = ['rejected', 'cancelled'];

    protected $fillable = ['business_id', 'branch_id', 'order_id', 'fulfilment', 'delivery_zone_id', 'online_status', 'customer_first_name',
        'customer_phone', 'idempotency_key', 'tracking_token_hash', 'tracking_token_encrypted', 'eta_at', 'reason', 'rider_employee_id',
        'rider_assigned_at', 'ip_address'];

    protected $casts = ['eta_at' => 'datetime', 'rider_assigned_at' => 'datetime', 'tracking_token_encrypted' => 'encrypted'];

    protected $hidden = ['tracking_token_hash', 'tracking_token_encrypted'];

    /** @return list<string> */
    public function next(): array
    {
        $to = self::FLOW[$this->online_status] ?? [];
        if ($this->online_status === 'ready') {
            $to = [$this->fulfilment === 'delivery' ? 'out_for_delivery' : 'completed'];
        }

        return $to;
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function zone(): BelongsTo
    {
        return $this->belongsTo(DeliveryZone::class, 'delivery_zone_id');
    }

    public function rider(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'rider_employee_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(OnlineOrderEvent::class)->orderBy('created_at')->orderBy('id');
    }
}
