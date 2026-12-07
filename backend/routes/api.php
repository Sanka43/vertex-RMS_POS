<?php

use App\Core\Authentication\AuthController;
use App\Core\Http\ApiResponse;
use App\Core\Licensing\Entitlements;
use App\Core\Tenant\TenantManager;
use App\Modules\Business\BranchController;
use App\Modules\Business\BusinessController;
use App\Modules\Business\TaxProfileController;
use App\Modules\Users\AuditLogController;
use App\Modules\Users\RoleController;
use App\Modules\Users\UserController;
use Illuminate\Support\Facades\Route;

Route::get('/health', fn () => ApiResponse::ok(['status' => 'up']));

Route::middleware(['tenant', 'throttle:120,1'])->group(function () {
    // Public: what a login screen needs before anyone has signed in.
    Route::get('/tenant', function (TenantManager $tenants, Entitlements $entitlements) {
        $tenant = $tenants->current();

        return ApiResponse::ok(['name' => $tenant->name, 'slug' => $tenant->slug, 'modules' => $entitlements->for($tenant)]);
    });

    Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:login');

    Route::middleware(['auth:sanctum', 'module:foundation'])->group(function () {
        Route::get('/auth/me', [AuthController::class, 'me']);
        Route::post('/auth/logout', [AuthController::class, 'logout']);

        Route::get('/businesses', [BusinessController::class, 'index'])->middleware('permission:business.view');
        Route::post('/businesses', [BusinessController::class, 'store'])->middleware('permission:business.manage');
        Route::patch('/businesses/{business}', [BusinessController::class, 'update'])->middleware('permission:business.manage')->whereUuid('business');

        Route::get('/branches', [BranchController::class, 'index'])->middleware('permission:branches.view');
        Route::post('/branches', [BranchController::class, 'store'])->middleware('permission:branches.manage');
        Route::get('/branches/{branch}', [BranchController::class, 'show'])->middleware('permission:branches.view')->whereUuid('branch');
        Route::patch('/branches/{branch}', [BranchController::class, 'update'])->middleware('permission:branches.manage')->whereUuid('branch');

        Route::get('/branches/{branch}/tax-profiles', [TaxProfileController::class, 'index'])->middleware('permission:branches.view')->whereUuid('branch');
        Route::post('/branches/{branch}/tax-profiles', [TaxProfileController::class, 'store'])->middleware('permission:tax.manage')->whereUuid('branch');
        Route::patch('/branches/{branch}/tax-profiles/{taxProfile}', [TaxProfileController::class, 'update'])->middleware('permission:tax.manage')->whereUuid(['branch', 'taxProfile']);

        Route::get('/users', [UserController::class, 'index'])->middleware('permission:users.view');
        Route::post('/users', [UserController::class, 'store'])->middleware('permission:users.manage');
        Route::patch('/users/{user}', [UserController::class, 'update'])->middleware('permission:users.manage')->whereUuid('user');

        Route::get('/roles', [RoleController::class, 'index'])->middleware('permission:roles.view');
        Route::post('/roles', [RoleController::class, 'store'])->middleware('permission:roles.manage');
        Route::put('/roles/{role}', [RoleController::class, 'update'])->middleware('permission:roles.manage')->whereUuid('role');
        Route::get('/permissions', [RoleController::class, 'permissions'])->middleware('permission:roles.view');

        Route::get('/audit-logs', AuditLogController::class)->middleware('permission:audit.view');
    });
});
