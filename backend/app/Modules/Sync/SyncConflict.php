<?php

namespace App\Modules\Sync;

use App\Core\Tenant\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An offline event the server could not apply as sent; a manager resolves it (spec §8.3). */
class SyncConflict extends TenantModel
{
    protected $table = 'offline_sync_conflicts';

    protected $guarded = ['id'];

    protected $casts = ['server_version' => 'array', 'client_version' => 'array', 'resolved_at' => 'datetime'];

    public function device(): BelongsTo
    {
        return $this->belongsTo(SyncDevice::class, 'device_id');
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(SyncEvent::class, 'event_id');
    }
}
