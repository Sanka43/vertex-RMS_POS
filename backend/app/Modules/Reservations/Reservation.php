<?php

namespace App\Modules\Reservations;

use App\Core\Tenant\TenantModel;

/** Staff-entered reservation (docs/m13-spec.md decisions 1–3). Status changes go through ReservationService::transition. */
class Reservation extends TenantModel
{
    public const STATUSES = ['pending', 'confirmed', 'seated', 'completed', 'cancelled', 'no_show'];

    /** Statuses that hold the table for their time slot (decision 3). */
    public const ACTIVE = ['pending', 'confirmed', 'seated'];

    public const SOURCES = ['phone', 'walk_in', 'admin'];

    /** Allowed transitions (decision 2). */
    public const FLOW = [
        'pending' => ['confirmed', 'cancelled', 'no_show'],
        'confirmed' => ['seated', 'cancelled', 'no_show'],
        'seated' => ['completed'],
    ];

    protected $fillable = ['business_id', 'branch_id', 'customer_id', 'guest_name', 'guest_phone', 'party_size', 'starts_at', 'duration_minutes',
        'special_requests', 'status', 'table_id', 'order_id', 'source', 'cancel_reason', 'seated_at', 'created_by'];

    protected $casts = ['starts_at' => 'datetime', 'seated_at' => 'datetime', 'party_size' => 'integer', 'duration_minutes' => 'integer'];
}
