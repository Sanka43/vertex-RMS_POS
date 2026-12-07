<?php

use App\Core\Tenant\TenantStatus;

it('allows only the defined status transitions', function () {
    expect(TenantStatus::Active->canBecome(TenantStatus::Suspended))->toBeTrue()
        ->and(TenantStatus::Suspended->canBecome(TenantStatus::Active))->toBeTrue()
        ->and(TenantStatus::Provisioning->canBecome(TenantStatus::Suspended))->toBeFalse()
        ->and(TenantStatus::Cancelled->canBecome(TenantStatus::Active))->toBeFalse();
});
