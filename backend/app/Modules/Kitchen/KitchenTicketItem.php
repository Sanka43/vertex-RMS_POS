<?php

namespace App\Modules\Kitchen;

use App\Core\Tenant\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class KitchenTicketItem extends TenantModel
{
    /** D5: forward order; `cancelled` sits outside it. */
    public const FLOW = ['pending', 'preparing', 'ready', 'served'];

    /** D7: ticket item status → order_lines.kitchen_status. */
    public const LINE_STATUS = ['pending' => 'sent', 'preparing' => 'preparing', 'ready' => 'ready', 'served' => 'served', 'cancelled' => 'cancelled'];

    /** Timestamp set when an item enters a status (cleared again on recall). */
    public const STAMP = ['preparing' => 'started_at', 'ready' => 'ready_at', 'served' => 'served_at', 'cancelled' => 'cancelled_at'];

    protected $guarded = ['id'];

    protected $casts = ['prep_minutes' => 'integer', 'quantity' => 'decimal:3', 'modifiers' => 'array', 'started_at' => 'datetime', 'ready_at' => 'datetime',
        'served_at' => 'datetime', 'cancelled_at' => 'datetime'];

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(KitchenTicket::class, 'ticket_id');
    }
}
