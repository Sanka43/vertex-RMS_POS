<?php

namespace App\Modules\Reservations;

use App\Core\Tenant\TenantModel;

/** Walk-in waitlist (docs/m13-spec.md decision 4). Position is by created_at among waiting/notified entries. */
class WaitlistEntry extends TenantModel
{
    public const STATUSES = ['waiting', 'notified', 'seated', 'left'];

    public const OPEN = ['waiting', 'notified'];

    public const FLOW = [
        'waiting' => ['notified', 'seated', 'left'],
        'notified' => ['seated', 'left'],
    ];

    protected $fillable = ['business_id', 'branch_id', 'guest_name', 'guest_phone', 'party_size', 'quoted_wait_minutes', 'status', 'table_id',
        'notified_at', 'seated_at', 'left_at', 'created_by'];

    protected $casts = ['party_size' => 'integer', 'quoted_wait_minutes' => 'integer', 'notified_at' => 'datetime', 'seated_at' => 'datetime', 'left_at' => 'datetime'];
}
