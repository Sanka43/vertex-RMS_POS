<?php

use App\Core\Http\ApiResponse;
use App\Core\Licensing\Entitlements;
use App\Core\Tenant\TenantManager;
use Illuminate\Support\Facades\Route;

Route::get('/health', fn () => ApiResponse::ok(['status' => 'up']));

Route::middleware(['tenant', 'throttle:120,1'])->group(function () {
    // Public: what a login screen needs before anyone has signed in.
    Route::get('/tenant', function (TenantManager $tenants, Entitlements $entitlements) {
        $tenant = $tenants->current();

        return ApiResponse::ok(['name' => $tenant->name, 'slug' => $tenant->slug, 'modules' => $entitlements->for($tenant)]);
    });
});
