<?php

namespace App\Modules\Qr;

use App\Core\Tenant\TenantModel;

/** One phone at one table (docs/m10b-security.md §4). The cookie is stored as a hash. */
class QrSession extends TenantModel
{
    public const IDLE_HOURS = 4;

    public const ABSOLUTE_HOURS = 12;

    protected $guarded = ['id'];

    protected $hidden = ['cookie_hash'];

    protected $casts = ['last_seen_at' => 'datetime', 'expires_at' => 'datetime', 'closed_at' => 'datetime'];

    public function isExpired(): bool
    {
        return $this->expires_at->isPast() || $this->last_seen_at->lt(now()->subHours(self::IDLE_HOURS));
    }

    public function isOpen(): bool
    {
        return $this->closed_at === null && ! $this->isExpired();
    }
}
