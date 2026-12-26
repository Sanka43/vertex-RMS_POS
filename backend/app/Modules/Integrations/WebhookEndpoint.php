<?php

namespace App\Modules\Integrations;

use App\Core\Tenant\TenantModel;

/** A tenant webhook endpoint (M14b). The signing secret is stored encrypted with APP_KEY and never returned after creation/rotation. */
class WebhookEndpoint extends TenantModel
{
    protected $fillable = ['name', 'url', 'secret_encrypted', 'events', 'is_active', 'created_by'];

    protected $hidden = ['secret_encrypted'];

    protected $casts = ['events' => 'array', 'is_active' => 'boolean'];
}
