<?php

namespace App\Modules\Kiosk;

use App\Core\Tenant\TenantModel;

/** A paired self-service device of one branch (docs/m13-spec.md §c decision 1). Only the token hash is stored. */
class Kiosk extends TenantModel
{
    public const STATUSES = ['active', 'disabled'];

    protected $fillable = ['business_id', 'branch_id', 'kiosk_code', 'name', 'status', 'token_hash', 'paired_at', 'last_seen_at', 'created_by'];

    protected $hidden = ['token_hash'];

    protected $casts = ['paired_at' => 'datetime', 'last_seen_at' => 'datetime'];
}
