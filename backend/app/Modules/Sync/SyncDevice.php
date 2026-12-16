<?php

namespace App\Modules\Sync;

use App\Core\Tenant\TenantModel;

/** A browser/terminal registered for offline POS at one branch (spec §6.17). */
class SyncDevice extends TenantModel
{
    protected $table = 'offline_sync_devices';

    protected $guarded = ['id'];

    protected $casts = ['last_sync_at' => 'datetime', 'revoked_at' => 'datetime', 'sync_version' => 'integer'];
}
