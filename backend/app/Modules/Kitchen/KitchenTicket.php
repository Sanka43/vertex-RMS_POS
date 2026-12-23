<?php

namespace App\Modules\Kitchen;

use App\Core\Tenant\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class KitchenTicket extends TenantModel
{
    public const ACTIVE = ['new', 'in_progress', 'ready'];

    public const STATUSES = ['held', 'new', 'in_progress', 'ready', 'completed', 'cancelled'];

    protected $guarded = ['id'];

    protected $casts = ['ticket_number' => 'integer', 'business_date' => 'date:Y-m-d', 'received_at' => 'datetime', 'completed_at' => 'datetime',
        'held_at' => 'datetime', 'fired_at' => 'datetime', 'kot_print_count' => 'integer'];

    public function items(): HasMany
    {
        return $this->hasMany(KitchenTicketItem::class, 'ticket_id')->orderBy('created_at')->orderBy('id');
    }

    public function station(): BelongsTo
    {
        return $this->belongsTo(KitchenStation::class, 'station_id');
    }
}
