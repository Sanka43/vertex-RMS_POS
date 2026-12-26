<?php

namespace App\Modules\Integrations;

use App\Core\Tenant\TenantModel;

/** A public API key (M14b). Only the HMAC of the key is stored. */
class ApiKey extends TenantModel
{
    protected $fillable = ['name', 'prefix', 'key_hash', 'scopes', 'status', 'last_used_at', 'revoked_at', 'created_by'];

    protected $hidden = ['key_hash'];

    protected $casts = ['scopes' => 'array', 'last_used_at' => 'datetime', 'revoked_at' => 'datetime'];
}
