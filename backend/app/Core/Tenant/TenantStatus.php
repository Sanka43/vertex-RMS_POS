<?php

namespace App\Core\Tenant;

enum TenantStatus: string
{
    case Provisioning = 'provisioning';
    case Active = 'active';
    case Suspended = 'suspended';
    case Cancelled = 'cancelled';

    public function canBecome(self $new): bool
    {
        return in_array($new, match ($this) {
            self::Provisioning => [self::Active, self::Cancelled],
            self::Active => [self::Suspended, self::Cancelled],
            self::Suspended => [self::Active, self::Cancelled],
            self::Cancelled => [],
        }, true);
    }
}
