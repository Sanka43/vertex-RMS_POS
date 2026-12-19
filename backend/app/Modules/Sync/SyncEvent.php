<?php

namespace App\Modules\Sync;

use App\Core\Tenant\TenantModel;

/** One pushed offline event and its outcome; event_uuid is the idempotency key (spec §8.2). */
class SyncEvent extends TenantModel
{
    protected $table = 'offline_sync_events';

    protected $guarded = ['id'];

    protected $casts = ['payload' => 'array', 'result' => 'array', 'occurred_at' => 'datetime', 'dismissed_at' => 'datetime'];
}
