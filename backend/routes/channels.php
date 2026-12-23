<?php

use App\Core\Authorization\Access;
use App\Core\Tenant\TenantManager;
use App\Modules\Business\Branch;
use App\Modules\Users\User;
use Illuminate\Support\Facades\Broadcast;

/*
 * M5 D11: one private kitchen channel per branch. /api/v1/broadcasting/auth runs behind the `tenant`
 * middleware (X-Tenant header) and Sanctum, so the user and branch come from the caller's tenant database.
 */
Broadcast::channel('tenant.{tenantId}.branch.{branchId}.kitchen', function (User $user, string $tenantId, string $branchId) {
    if (app(TenantManager::class)->current()?->id !== $tenantId || ! preg_match('/^[0-9a-f-]{36}$/i', $branchId)) {
        return false;
    }
    $branch = Branch::query()->find($branchId);
    $access = app(Access::class);

    return $branch !== null && ($access->allows($user, 'kds.view', $branch->business_id, $branch->id)
        || $access->allows($user, 'orders.view', $branch->business_id, $branch->id));
});

// M10d d2: front-of-house "order ready" toasts; orders.view in that branch.
Broadcast::channel('tenant.{tenantId}.branch.{branchId}.foh', function (User $user, string $tenantId, string $branchId) {
    if (app(TenantManager::class)->current()?->id !== $tenantId || ! preg_match('/^[0-9a-f-]{36}$/i', $branchId)) {
        return false;
    }
    $branch = Branch::query()->find($branchId);

    return $branch !== null && app(Access::class)->allows($user, 'orders.view', $branch->business_id, $branch->id);
});
