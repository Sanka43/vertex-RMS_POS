<?php

use App\Core\Authentication\AuthController;
use App\Core\Http\ApiResponse;
use App\Core\Licensing\Entitlements;
use App\Core\Platform\PlatformAuthController;
use App\Core\Platform\PlatformBackupController;
use App\Core\Platform\PlatformCatalogController;
use App\Core\Platform\PlatformTenantController;
use App\Core\Platform\PlatformTwoFactorController;
use App\Core\Tenant\TenantManager;
use App\Modules\Business\BranchController;
use App\Modules\Business\BusinessController;
use App\Modules\Business\TaxProfileController;
use App\Modules\Customers\CustomerController;
use App\Modules\Customers\CustomerNoteController;
use App\Modules\Customers\FeedbackController;
use App\Modules\Customers\LoyaltyController;
use App\Modules\Customers\LoyaltyRedemptionController;
use App\Modules\Customers\SegmentController;
use App\Modules\Finance\ExpenseController;
use App\Modules\Finance\FinanceController;
use App\Modules\Integrations\IntegrationController;
use App\Modules\Integrations\NotificationController;
use App\Modules\Inventory\InventoryController;
use App\Modules\Inventory\PurchasingController;
use App\Modules\Inventory\RecipeController;
use App\Modules\Inventory\StockFlowController;
use App\Modules\Inventory\StockOpsController;
use App\Modules\Kiosk\KioskController;
use App\Modules\Kitchen\StationController;
use App\Modules\Kitchen\TicketController;
use App\Modules\Menu\BranchMenuController;
use App\Modules\Menu\ComboController;
use App\Modules\Menu\MenuCategoryController;
use App\Modules\Menu\MenuCsvController;
use App\Modules\Menu\MenuItemController;
use App\Modules\Menu\MenuScheduleController;
use App\Modules\Menu\ModifierGroupController;
use App\Modules\Online\OnlineController;
use App\Modules\Pos\BillController;
use App\Modules\Pos\CashDrawerController;
use App\Modules\Pos\OrderController;
use App\Modules\Pos\OrderMoveController;
use App\Modules\Pos\PaymentController;
use App\Modules\Pos\ReceiptController;
use App\Modules\Pos\RefundController;
use App\Modules\Pos\ShiftController;
use App\Modules\Pos\SplitController;
use App\Modules\Promotions\PromotionController;
use App\Modules\Qr\QrController;
use App\Modules\Reports\AnalyticsController;
use App\Modules\Reports\DashboardController;
use App\Modules\Reports\ReportController;
use App\Modules\Reservations\ReservationController;
use App\Modules\Reservations\WaitlistController;
use App\Modules\Staff\AttendanceController;
use App\Modules\Staff\EmployeeController;
use App\Modules\Staff\RotaController;
use App\Modules\Staff\StaffReportController;
use App\Modules\Sync\SyncController;
use App\Modules\Tables\FloorController;
use App\Modules\Tables\TableController;
use App\Modules\Users\AuditLogController;
use App\Modules\Users\RoleController;
use App\Modules\Users\UserController;
use Illuminate\Support\Facades\Route;

Route::get('/health', fn () => ApiResponse::ok(['status' => 'up']));

// M8 platform console (docs/m8-spec.md): control plane only, no `tenant` middleware, own `platform` guard.
Route::prefix('platform')->group(function () {
    Route::post('/auth/login', [PlatformAuthController::class, 'login'])->middleware('throttle:platform-login');
    // Second step, before there is a token (docs/m9-2fa.md). confirm and verify count attempts themselves.
    Route::post('/auth/2fa/enroll', [PlatformTwoFactorController::class, 'enroll'])->middleware('throttle:30,1,platform-2fa-enroll');
    Route::post('/auth/2fa/confirm', [PlatformTwoFactorController::class, 'confirm']);
    Route::post('/auth/2fa/verify', [PlatformTwoFactorController::class, 'verify']);

    Route::middleware(['auth:platform', 'throttle:120,1'])->group(function () {
        Route::get('/auth/me', [PlatformAuthController::class, 'me']);
        Route::post('/auth/logout', [PlatformAuthController::class, 'logout']);
        Route::post('/auth/2fa/recovery-codes', [PlatformTwoFactorController::class, 'recoveryCodes']);

        Route::get('/tenants', [PlatformTenantController::class, 'index'])->middleware('platform.permission:platform.tenants.view');
        Route::post('/tenants', [PlatformTenantController::class, 'store'])->middleware('platform.permission:platform.tenants.manage');
        Route::get('/tenants/{tenant}', [PlatformTenantController::class, 'show'])->middleware('platform.permission:platform.tenants.view')->whereUuid('tenant');
        Route::post('/tenants/{tenant}/status', [PlatformTenantController::class, 'status'])->middleware('platform.permission:platform.tenants.manage')->whereUuid('tenant');
        Route::put('/tenants/{tenant}/plan', [PlatformTenantController::class, 'plan'])->middleware('platform.permission:platform.tenants.manage')->whereUuid('tenant');
        Route::put('/tenants/{tenant}/modules', [PlatformTenantController::class, 'modules'])->middleware('platform.permission:platform.tenants.manage')->whereUuid('tenant');

        Route::get('/plans', [PlatformCatalogController::class, 'plans'])->middleware('platform.permission:platform.plans.view');
        Route::get('/modules', [PlatformCatalogController::class, 'modules'])->middleware('platform.permission:platform.plans.view');
        Route::get('/audit', [PlatformCatalogController::class, 'audit'])->middleware('platform.permission:platform.audit.view');
        Route::get('/backups', [PlatformBackupController::class, 'index'])->middleware('platform.permission:platform.backups.view');
    });
});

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

        // M14b notifications (docs/m14-spec.md "b. API"): own inbox and preferences need only sign-in.
        $n = NotificationController::class;
        Route::get('/notifications', [$n, 'index']);
        Route::post('/notifications/read-all', [$n, 'readAll']);
        Route::post('/notifications/{notification}/read', [$n, 'read'])->whereUuid('notification');
        Route::get('/notification-preferences', [$n, 'preferences']);
        Route::put('/notification-preferences', [$n, 'updatePreferences']);
        Route::get('/users/{user}/notification-preferences', [$n, 'preferences'])->middleware('permission:notifications.manage')->whereUuid('user');
        Route::put('/users/{user}/notification-preferences', [$n, 'updatePreferences'])->middleware('permission:notifications.manage')->whereUuid('user');

        // M14b webhooks, API keys, integration log and health. Tenant-wide grant checked in the controller.
        $i = IntegrationController::class;
        Route::get('/webhooks', [$i, 'webhooks'])->middleware('permission:integrations.manage');
        Route::post('/webhooks', [$i, 'storeWebhook'])->middleware('permission:integrations.manage');
        Route::patch('/webhooks/{endpoint}', [$i, 'updateWebhook'])->middleware('permission:integrations.manage')->whereUuid('endpoint');
        Route::delete('/webhooks/{endpoint}', [$i, 'destroyWebhook'])->middleware('permission:integrations.manage')->whereUuid('endpoint');
        Route::post('/webhooks/{endpoint}/rotate-secret', [$i, 'rotateWebhook'])->middleware('permission:integrations.manage')->whereUuid('endpoint');
        Route::post('/webhooks/{endpoint}/test', [$i, 'testWebhook'])->middleware('permission:integrations.manage')->whereUuid('endpoint');
        Route::get('/webhooks/{endpoint}/deliveries', [$i, 'deliveries'])->middleware('permission:integrations.view')->whereUuid('endpoint');
        Route::post('/webhooks/{endpoint}/deliveries/{delivery}/replay', [$i, 'replay'])->middleware('permission:integrations.manage')->whereUuid(['endpoint', 'delivery']);
        Route::get('/api-keys', [$i, 'keys'])->middleware('permission:apikeys.manage');
        Route::post('/api-keys', [$i, 'storeKey'])->middleware('permission:apikeys.manage');
        Route::post('/api-keys/{key}/rotate', [$i, 'rotateKey'])->middleware('permission:apikeys.manage')->whereUuid('key');
        Route::post('/api-keys/{key}/revoke', [$i, 'revokeKey'])->middleware('permission:apikeys.manage')->whereUuid('key');
        Route::get('/integrations/logs', [$i, 'logs'])->middleware('permission:integrations.view');
        Route::get('/integrations/health', [$i, 'health'])->middleware('permission:integrations.view');

        Route::get('/audit-logs', AuditLogController::class)->middleware('permission:audit.view');

        // M3: business menu. No DELETE routes: archive/restore or is_active only (D3).
        Route::middleware('permission:menu.view')->group(function () {
            Route::get('/menu-categories', [MenuCategoryController::class, 'index']);
            Route::get('/promotions', [PromotionController::class, 'index']);
            Route::get('/promotions/{promotion}', [PromotionController::class, 'show'])->whereUuid('promotion');
            Route::get('/menu-items', [MenuItemController::class, 'index']);
            Route::get('/menu-items/export', [MenuCsvController::class, 'export']);
            Route::get('/menu-items/{item}', [MenuItemController::class, 'show'])->whereUuid('item');
            Route::get('/menu-items/{item}/schedules', [MenuScheduleController::class, 'index'])->whereUuid('item');
            Route::get('/modifier-groups', [ModifierGroupController::class, 'index']);
            Route::get('/modifier-groups/{group}', [ModifierGroupController::class, 'show'])->whereUuid('group');
            Route::get('/branches/{branch}/menu', [BranchMenuController::class, 'show'])->whereUuid('branch');
        });

        Route::middleware('permission:menu.manage')->group(function () {
            Route::post('/menu-categories', [MenuCategoryController::class, 'store']);
            // M10c §c3: promotions.
            Route::post('/promotions', [PromotionController::class, 'store']);
            Route::patch('/promotions/{promotion}', [PromotionController::class, 'update'])->whereUuid('promotion');
            Route::delete('/promotions/{promotion}', [PromotionController::class, 'destroy'])->whereUuid('promotion');
            Route::patch('/menu-categories/{category}', [MenuCategoryController::class, 'update'])->whereUuid('category');
            Route::post('/menu-categories/{category}/archive', [MenuCategoryController::class, 'archive'])->whereUuid('category');
            Route::post('/menu-categories/{category}/restore', [MenuCategoryController::class, 'restore'])->whereUuid('category');

            Route::post('/menu-items', [MenuItemController::class, 'store']);
            Route::post('/menu-items/import', [MenuCsvController::class, 'import'])->middleware('throttle:menu-import');
            Route::patch('/menu-items/{item}', [MenuItemController::class, 'update'])->whereUuid('item');
            Route::post('/menu-items/{item}/image', [MenuItemController::class, 'uploadImage'])->whereUuid('item');
            Route::delete('/menu-items/{item}/image', [MenuItemController::class, 'deleteImage'])->whereUuid('item');
            Route::post('/menu-items/{item}/archive', [MenuItemController::class, 'archive'])->whereUuid('item');
            Route::post('/menu-items/{item}/restore', [MenuItemController::class, 'restore'])->whereUuid('item');
            Route::put('/menu-items/{item}/schedules', [MenuScheduleController::class, 'update'])->whereUuid('item');
            Route::put('/menu-items/{item}/combo-groups', [ComboController::class, 'update'])->whereUuid('item'); // M10d §d4
            Route::put('/menu-items/{item}/modifier-groups', [MenuItemController::class, 'modifierGroups'])->whereUuid('item');
            Route::post('/menu-items/{item}/variants', [MenuItemController::class, 'storeVariant'])->whereUuid('item');
            Route::patch('/menu-items/{item}/variants/{variant}', [MenuItemController::class, 'updateVariant'])->whereUuid(['item', 'variant']);

            Route::post('/modifier-groups', [ModifierGroupController::class, 'store']);
            Route::patch('/modifier-groups/{group}', [ModifierGroupController::class, 'update'])->whereUuid('group');
            Route::post('/modifier-groups/{group}/archive', [ModifierGroupController::class, 'archive'])->whereUuid('group');
            Route::post('/modifier-groups/{group}/restore', [ModifierGroupController::class, 'restore'])->whereUuid('group');
            Route::post('/modifier-groups/{group}/options', [ModifierGroupController::class, 'storeOption'])->whereUuid('group');
            Route::patch('/modifier-groups/{group}/options/{option}', [ModifierGroupController::class, 'updateOption'])->whereUuid(['group', 'option']);

            Route::put('/branches/{branch}/menu-prices', [BranchMenuController::class, 'prices'])->whereUuid('branch');
            Route::put('/branches/{branch}/menu-items/{item}/tax-profiles', [BranchMenuController::class, 'taxProfiles'])->whereUuid(['branch', 'item']);
        });

        // M3: floors and tables (branch data).
        Route::get('/branches/{branch}/floors', [FloorController::class, 'index'])->middleware('permission:tables.view')->whereUuid('branch');
        Route::get('/branches/{branch}/tables', [TableController::class, 'index'])->middleware('permission:tables.view')->whereUuid('branch');

        Route::middleware('permission:tables.manage')->group(function () {
            Route::post('/branches/{branch}/floors', [FloorController::class, 'store'])->whereUuid('branch');
            Route::patch('/branches/{branch}/floors/{floor}', [FloorController::class, 'update'])->whereUuid(['branch', 'floor']);
            Route::post('/branches/{branch}/floors/{floor}/archive', [FloorController::class, 'archive'])->whereUuid(['branch', 'floor']);
            Route::post('/branches/{branch}/floors/{floor}/restore', [FloorController::class, 'restore'])->whereUuid(['branch', 'floor']);
            Route::put('/branches/{branch}/floors/{floor}/layout', [FloorController::class, 'layout'])->whereUuid(['branch', 'floor']); // M10c c5

            Route::post('/branches/{branch}/tables', [TableController::class, 'store'])->whereUuid('branch');
            Route::patch('/branches/{branch}/tables/{table}', [TableController::class, 'update'])->whereUuid(['branch', 'table']);
            Route::patch('/branches/{branch}/tables/{table}/status', [TableController::class, 'status'])->whereUuid(['branch', 'table']);
            Route::post('/branches/{branch}/tables/{table}/archive', [TableController::class, 'archive'])->whereUuid(['branch', 'table']);
            Route::post('/branches/{branch}/tables/{table}/restore', [TableController::class, 'restore'])->whereUuid(['branch', 'table']);
        });

        // M4 POS (docs/m4-spec.md section 5). Branch scope is checked in the controllers; no DELETE routes.
        $o = ['branch', 'order'];
        Route::get('/branches/{branch}/pos/tables', [OrderController::class, 'tables'])->middleware('permission:orders.view')->whereUuid('branch');
        Route::get('/branches/{branch}/orders', [OrderController::class, 'index'])->middleware('permission:orders.view')->whereUuid('branch');
        Route::post('/branches/{branch}/orders', [OrderController::class, 'store'])->middleware('permission:orders.manage')->whereUuid('branch');
        Route::get('/branches/{branch}/orders/{order}', [OrderController::class, 'show'])->middleware('permission:orders.view')->whereUuid($o);
        Route::patch('/branches/{branch}/orders/{order}', [OrderController::class, 'update'])->middleware('permission:orders.manage')->whereUuid($o);
        Route::get('/branches/{branch}/waiters', [OrderController::class, 'waiters'])->middleware('permission:orders.view')->whereUuid('branch');
        Route::patch('/branches/{branch}/orders/{order}/assign', [OrderController::class, 'assign'])->middleware('permission:pos.order.assign')->whereUuid($o);
        Route::post('/branches/{branch}/orders/{order}/lines', [OrderController::class, 'addLines'])->middleware('permission:orders.manage')->whereUuid($o);
        Route::post('/branches/{branch}/orders/{order}/lines/{line}/void', [OrderController::class, 'voidLine'])->middleware('permission:orders.manage')->whereUuid([...$o, 'line']);
        Route::put('/branches/{branch}/orders/{order}/discount', [OrderController::class, 'discount'])->middleware('permission:pos.discount')->whereUuid($o);
        Route::put('/branches/{branch}/orders/{order}/loyalty-redemption', [LoyaltyRedemptionController::class, 'store'])->middleware('permission:loyalty.redeem')->whereUuid($o);
        Route::delete('/branches/{branch}/orders/{order}/loyalty-redemption', [LoyaltyRedemptionController::class, 'destroy'])->middleware('permission:loyalty.redeem')->whereUuid($o);
        Route::put('/branches/{branch}/orders/{order}/lines/{line}/discount', [OrderController::class, 'lineDiscount'])->middleware('permission:pos.discount')->whereUuid([...$o, 'line']);
        Route::post('/branches/{branch}/orders/{order}/cancel', [OrderController::class, 'cancel'])->middleware('permission:orders.cancel')->whereUuid($o);
        // M10 §2 / §3
        Route::post('/branches/{branch}/orders/{order}/hold', [OrderMoveController::class, 'hold'])->middleware('permission:orders.manage')->whereUuid($o);
        Route::post('/branches/{branch}/orders/{order}/resume', [OrderMoveController::class, 'resume'])->middleware('permission:orders.manage')->whereUuid($o);
        Route::post('/branches/{branch}/orders/{order}/transfer', [OrderMoveController::class, 'transfer'])->middleware('permission:orders.manage')->whereUuid($o);
        Route::post('/branches/{branch}/orders/{order}/merge', [OrderMoveController::class, 'merge'])->middleware(['permission:orders.manage', 'permission:orders.cancel'])->whereUuid($o);
        Route::post('/branches/{branch}/orders/{order}/lines/move', [OrderMoveController::class, 'moveLines'])->middleware('permission:orders.manage')->whereUuid($o);
        Route::post('/branches/{branch}/orders/{order}/bill', [BillController::class, 'issue'])->middleware('permission:orders.manage')->whereUuid($o);
        Route::post('/branches/{branch}/orders/{order}/reopen', [BillController::class, 'reopen'])->middleware('permission:orders.cancel')->whereUuid($o);
        Route::post('/branches/{branch}/bills/{bill}/split', [SplitController::class, 'store'])->middleware('permission:orders.manage')->whereUuid(['branch', 'bill']);
        Route::delete('/branches/{branch}/bills/{bill}/split', [SplitController::class, 'destroy'])->middleware('permission:orders.manage')->whereUuid(['branch', 'bill']);
        Route::patch('/branches/{branch}/orders/{order}/lines/{line}/seat', [SplitController::class, 'seat'])->middleware('permission:orders.manage')->whereUuid(['branch', 'order', 'line']);
        Route::get('/branches/{branch}/bills/{bill}', [BillController::class, 'show'])->middleware('permission:orders.view')->whereUuid(['branch', 'bill']);
        Route::post('/branches/{branch}/bills/{bill}/payments', [PaymentController::class, 'store'])->middleware('permission:payments.take')->whereUuid(['branch', 'bill']);
        Route::post('/branches/{branch}/payments/{payment}/void', [PaymentController::class, 'void'])->middleware('permission:pos.payment.void')->whereUuid(['branch', 'payment']);
        Route::get('/branches/{branch}/orders/{order}/refunds', [RefundController::class, 'index'])->middleware('permission:orders.view')->whereUuid($o);
        Route::post('/branches/{branch}/orders/{order}/refunds', [RefundController::class, 'store'])->middleware('permission:pos.refund')->whereUuid($o);
        Route::get('/branches/{branch}/bills/{bill}/receipt', [ReceiptController::class, 'show'])->middleware('permission:orders.view')->whereUuid(['branch', 'bill']);
        Route::post('/branches/{branch}/bills/{bill}/receipt/printed', [ReceiptController::class, 'printed'])->middleware('permission:orders.view')->whereUuid(['branch', 'bill']);

        // M10a shifts and cash-up (docs/m10-spec.md §1). Own-shift vs view_all scope is checked in ShiftController.
        $sh = ['branch', 'shift'];
        Route::get('/branches/{branch}/cash-drawers', [CashDrawerController::class, 'index'])->middleware('permission:pos.shift')->whereUuid('branch');
        Route::post('/branches/{branch}/cash-drawers', [CashDrawerController::class, 'store'])->middleware('permission:branches.manage')->whereUuid('branch');
        Route::patch('/branches/{branch}/cash-drawers/{drawer}', [CashDrawerController::class, 'update'])->middleware('permission:branches.manage')->whereUuid(['branch', 'drawer']);
        Route::get('/branches/{branch}/shifts', [ShiftController::class, 'index'])->middleware('permission:pos.shift')->whereUuid('branch');
        Route::get('/branches/{branch}/shifts/current', [ShiftController::class, 'current'])->middleware('permission:pos.shift')->whereUuid('branch');
        Route::post('/branches/{branch}/shifts', [ShiftController::class, 'store'])->middleware('permission:pos.shift')->whereUuid('branch');
        Route::get('/branches/{branch}/shifts/{shift}/report', [ShiftController::class, 'show'])->middleware('permission:pos.shift')->whereUuid($sh);
        Route::post('/branches/{branch}/shifts/{shift}/movements', [ShiftController::class, 'movement'])->middleware('permission:pos.shift')->whereUuid($sh);
        Route::post('/branches/{branch}/shifts/{shift}/close', [ShiftController::class, 'close'])->middleware('permission:pos.shift')->whereUuid($sh);

        // M6 offline sync (docs/m6-spec.md). Device and branch scope are checked in SyncController.
        Route::post('/sync/devices', [SyncController::class, 'register'])->middleware('permission:pos.offline');
        Route::delete('/sync/devices/{device}', [SyncController::class, 'revoke'])->middleware('permission:pos.offline')->whereUuid('device');
        Route::get('/sync/pull', [SyncController::class, 'pull'])->middleware('permission:pos.offline');
        Route::post('/sync/push', [SyncController::class, 'push'])->middleware(['permission:pos.offline', 'throttle:sync-push']);
        Route::get('/sync/conflicts', [SyncController::class, 'conflicts'])->middleware('permission:sync.conflicts.manage');
        Route::post('/sync/events/{event_uuid}/dismiss', [SyncController::class, 'dismiss'])->middleware('permission:pos.offline')->whereUuid('event_uuid');
        Route::post('/sync/conflicts/{conflict}/resolve', [SyncController::class, 'resolve'])->middleware('permission:sync.conflicts.manage')->whereUuid('conflict');
        // M5 kitchen display (docs/m5-spec.md section 5). Branch scope is checked in the controllers; no DELETE routes.
        $b = 'branch';
        Route::post('/branches/{branch}/orders/{order}/send', [TicketController::class, 'send'])->middleware('permission:kds.send')->whereUuid($o);
        Route::get('/branches/{branch}/kitchen/stations', [StationController::class, 'index'])->middleware('permission:kds.view')->whereUuid($b);
        Route::post('/branches/{branch}/kitchen/stations', [StationController::class, 'store'])->middleware('permission:kds.stations.manage')->whereUuid($b);
        Route::patch('/branches/{branch}/kitchen/stations/{station}', [StationController::class, 'update'])->middleware('permission:kds.stations.manage')->whereUuid([$b, 'station']);
        Route::post('/branches/{branch}/kitchen/stations/{station}/archive', [StationController::class, 'archive'])->middleware('permission:kds.stations.manage')->whereUuid([$b, 'station']);
        Route::post('/branches/{branch}/kitchen/stations/{station}/restore', [StationController::class, 'restore'])->middleware('permission:kds.stations.manage')->whereUuid([$b, 'station']);
        Route::put('/branches/{branch}/kitchen/stations/{station}/items', [StationController::class, 'items'])->middleware('permission:kds.stations.manage')->whereUuid([$b, 'station']);
        Route::get('/branches/{branch}/kitchen/routes', [StationController::class, 'routes'])->middleware('permission:kds.view')->whereUuid($b);
        Route::get('/branches/{branch}/kitchen/tickets', [TicketController::class, 'index'])->middleware('permission:kds.view')->whereUuid($b);
        Route::get('/branches/{branch}/kitchen/tickets/{ticket}', [TicketController::class, 'show'])->middleware('permission:kds.view')->whereUuid([$b, 'ticket']);
        Route::post('/branches/{branch}/kitchen/tickets/{ticket}/bump', [TicketController::class, 'bump'])->middleware('permission:kds.update')->whereUuid([$b, 'ticket']);
        Route::post('/branches/{branch}/kitchen/tickets/{ticket}/recall', [TicketController::class, 'recall'])->middleware('permission:kds.update')->whereUuid([$b, 'ticket']);
        Route::post('/branches/{branch}/kitchen/tickets/{ticket}/fire', [TicketController::class, 'fire'])->middleware('permission:kds.send')->whereUuid([$b, 'ticket']);
        Route::post('/branches/{branch}/kitchen/tickets/{ticket}/hold', [TicketController::class, 'hold'])->middleware('permission:kds.update')->whereUuid([$b, 'ticket']);
        Route::post('/branches/{branch}/kitchen/tickets/{ticket}/kot-printed', [TicketController::class, 'kotPrinted'])->middleware('permission:kds.view')->whereUuid([$b, 'ticket']);
        Route::patch('/branches/{branch}/kitchen/tickets/{ticket}/priority', [TicketController::class, 'priority'])->middleware('permission:kds.update')->whereUuid([$b, 'ticket']);
        Route::post('/branches/{branch}/kitchen/ticket-items/{item}/bump', [TicketController::class, 'bumpItem'])->middleware('permission:kds.update')->whereUuid([$b, 'item']);
        Route::post('/branches/{branch}/kitchen/ticket-items/{item}/recall', [TicketController::class, 'recallItem'])->middleware('permission:kds.update')->whereUuid([$b, 'item']);

        // M7 basic inventory (docs/m7-spec.md). Branch scope (branch_id or {branch}) is checked in InventoryController.
        Route::middleware('module:inventory')->group(function () use ($b) {
            Route::get('/inventory/units', [InventoryController::class, 'units'])->middleware('permission:inventory.view');
            Route::post('/inventory/units', [InventoryController::class, 'storeUnit'])->middleware('permission:inventory.manage');
            Route::get('/inventory/categories', [InventoryController::class, 'categories'])->middleware('permission:inventory.view');
            Route::post('/inventory/categories', [InventoryController::class, 'storeCategory'])->middleware('permission:inventory.manage');
            Route::get('/inventory/items', [InventoryController::class, 'items'])->middleware('permission:inventory.view');
            Route::post('/inventory/items', [InventoryController::class, 'storeItem'])->middleware('permission:inventory.manage');
            Route::put('/inventory/items/{item}', [InventoryController::class, 'updateItem'])->middleware('permission:inventory.manage')->whereUuid('item');
            Route::put('/inventory/items/{item}/branches/{branch}', [InventoryController::class, 'branchSettings'])->middleware('permission:inventory.manage')->whereUuid(['item', $b]);
            Route::get('/menu-items/{item}/stock-links', [InventoryController::class, 'links'])->middleware('permission:inventory.view')->whereUuid('item');
            Route::put('/menu-items/{item}/stock-links', [InventoryController::class, 'saveLinks'])->middleware('permission:inventory.manage')->whereUuid('item');
            Route::post('/branches/{branch}/stock/adjustments', [InventoryController::class, 'adjust'])->middleware('permission:inventory.adjust')->whereUuid($b);
            Route::post('/branches/{branch}/stock/opening', [InventoryController::class, 'opening'])->middleware('permission:inventory.adjust')->whereUuid($b);
            Route::get('/branches/{branch}/stock/movements', [InventoryController::class, 'movements'])->middleware('permission:inventory.view')->whereUuid($b);
            Route::get('/branches/{branch}/stock/low', [InventoryController::class, 'low'])->middleware('permission:inventory.view')->whereUuid($b);
            Route::get('/branches/{branch}/stock/summary', [InventoryController::class, 'summary'])->middleware('permission:inventory.view')->whereUuid($b);

            // M11a inventory foundation (docs/m11-spec.md §a): stores, item units, wastage, counts, reorder suggestions.
            Route::get('/branches/{branch}/inventory/locations', [StockOpsController::class, 'locations'])->middleware('permission:inventory.view')->whereUuid($b);
            Route::post('/branches/{branch}/inventory/locations', [StockOpsController::class, 'storeLocation'])->middleware('permission:inventory.manage')->whereUuid($b);
            Route::patch('/branches/{branch}/inventory/locations/{location}', [StockOpsController::class, 'updateLocation'])->middleware('permission:inventory.manage')->whereUuid([$b, 'location']);
            Route::get('/inventory/items/{item}/units', [StockOpsController::class, 'units'])->middleware('permission:inventory.view')->whereUuid('item');
            Route::put('/inventory/items/{item}/units', [StockOpsController::class, 'saveUnits'])->middleware('permission:inventory.manage')->whereUuid('item');
            Route::get('/branches/{branch}/stock/wastage/options', [StockOpsController::class, 'wastageOptions'])->middleware('permission:inventory.wastage')->whereUuid($b);
            Route::get('/branches/{branch}/stock/wastage', [StockOpsController::class, 'wastageList'])->middleware('permission:inventory.wastage')->whereUuid($b);
            Route::post('/branches/{branch}/stock/wastage', [StockOpsController::class, 'wastage'])->middleware('permission:inventory.wastage')->whereUuid($b);
            Route::get('/branches/{branch}/stock/counts', [StockOpsController::class, 'countList'])->middleware('permission:inventory.adjust')->whereUuid($b);
            Route::post('/branches/{branch}/stock/counts', [StockOpsController::class, 'countStart'])->middleware('permission:inventory.adjust')->whereUuid($b);
            Route::get('/branches/{branch}/stock/counts/{count}', [StockOpsController::class, 'countShow'])->middleware('permission:inventory.adjust')->whereUuid([$b, 'count']);
            Route::put('/branches/{branch}/stock/counts/{count}/lines', [StockOpsController::class, 'countLines'])->middleware('permission:inventory.adjust')->whereUuid([$b, 'count']);
            Route::post('/branches/{branch}/stock/counts/{count}/submit', [StockOpsController::class, 'countSubmit'])->middleware('permission:inventory.adjust')->whereUuid([$b, 'count']);
            Route::post('/branches/{branch}/stock/counts/{count}/post', [StockOpsController::class, 'countPost'])->middleware('permission:inventory.adjust')->whereUuid([$b, 'count']);
            Route::post('/branches/{branch}/stock/counts/{count}/cancel', [StockOpsController::class, 'countCancel'])->middleware('permission:inventory.adjust')->whereUuid([$b, 'count']);
            Route::get('/branches/{branch}/stock/reorder-suggestions', [StockOpsController::class, 'reorder'])->middleware('permission:inventory.view')->whereUuid($b);

            // M11b recipes and food cost (docs/m11-spec.md §b). Business-wide; branch_id names the scope (RecipeController).
            Route::get('/menu-items/{item}/recipes', [RecipeController::class, 'forMenuItem'])->middleware('permission:inventory.view')->whereUuid('item');
            Route::post('/menu-items/{item}/recipes', [RecipeController::class, 'storeForMenuItem'])->middleware('permission:inventory.manage')->whereUuid('item');
            Route::post('/menu-items/{item}/recipes/from-links', [RecipeController::class, 'fromLinks'])->middleware('permission:inventory.manage')->whereUuid('item');
            Route::get('/recipes', [RecipeController::class, 'index'])->middleware('permission:inventory.view');
            Route::post('/recipes', [RecipeController::class, 'storePrep'])->middleware('permission:inventory.manage');
            Route::get('/recipes/{recipe}', [RecipeController::class, 'show'])->middleware('permission:inventory.view')->whereUuid('recipe');
            Route::put('/recipes/{recipe}', [RecipeController::class, 'update'])->middleware('permission:inventory.manage')->whereUuid('recipe');
            Route::post('/recipes/{recipe}/activate', [RecipeController::class, 'activate'])->middleware('permission:inventory.manage')->whereUuid('recipe');
            Route::post('/recipes/{recipe}/archive', [RecipeController::class, 'archive'])->middleware('permission:inventory.manage')->whereUuid('recipe');
            Route::get('/recipes/{recipe}/cost', [RecipeController::class, 'cost'])->middleware('permission:inventory.view')->whereUuid('recipe');
            Route::get('/branches/{branch}/food-cost', [RecipeController::class, 'foodCost'])->middleware('permission:inventory.view')->whereUuid($b);

            // M11c suppliers and purchasing (docs/m11-spec.md decision 8, §c; spec §6.11).
            $p = PurchasingController::class;
            Route::get('/suppliers', [$p, 'suppliers'])->middleware('permission:purchasing.view');
            Route::post('/suppliers', [$p, 'storeSupplier'])->middleware('permission:purchasing.manage');
            Route::get('/suppliers/{supplier}', [$p, 'showSupplier'])->middleware('permission:purchasing.view')->whereUuid('supplier');
            Route::patch('/suppliers/{supplier}', [$p, 'updateSupplier'])->middleware('permission:purchasing.manage')->whereUuid('supplier');
            Route::get('/inventory/items/{item}/purchase-costs', [$p, 'costHistory'])->middleware('permission:purchasing.view')->whereUuid('item');
            Route::get('/branches/{branch}/purchase-orders', [$p, 'orders'])->middleware('permission:purchasing.view')->whereUuid($b);
            Route::post('/branches/{branch}/purchase-orders', [$p, 'storeOrder'])->middleware('permission:purchasing.manage')->whereUuid($b);
            Route::get('/branches/{branch}/purchase-orders/{order}', [$p, 'showOrder'])->middleware('permission:purchasing.view')->whereUuid([$b, 'order']);
            Route::put('/branches/{branch}/purchase-orders/{order}', [$p, 'updateOrder'])->middleware('permission:purchasing.manage')->whereUuid([$b, 'order']);
            Route::post('/branches/{branch}/purchase-orders/{order}/submit', [$p, 'submitOrder'])->middleware('permission:purchasing.manage')->whereUuid([$b, 'order']);
            Route::post('/branches/{branch}/purchase-orders/{order}/approve', [$p, 'approveOrder'])->middleware('permission:purchasing.approve')->whereUuid([$b, 'order']);
            Route::post('/branches/{branch}/purchase-orders/{order}/reject', [$p, 'rejectOrder'])->middleware('permission:purchasing.approve')->whereUuid([$b, 'order']);
            Route::post('/branches/{branch}/purchase-orders/{order}/cancel', [$p, 'cancelOrder'])->middleware('permission:purchasing.manage')->whereUuid([$b, 'order']);
            Route::post('/branches/{branch}/purchase-orders/{order}/receipts', [$p, 'receive'])->middleware('permission:purchasing.receive')->whereUuid([$b, 'order']);
            Route::get('/branches/{branch}/goods-receipts', [$p, 'receipts'])->middleware('permission:purchasing.view')->whereUuid($b);
            Route::get('/branches/{branch}/goods-receipts/{receipt}', [$p, 'showReceipt'])->middleware('permission:purchasing.view')->whereUuid([$b, 'receipt']);
            Route::get('/branches/{branch}/supplier-invoices', [$p, 'invoices'])->middleware('permission:purchasing.view')->whereUuid($b);
            Route::post('/branches/{branch}/supplier-invoices', [$p, 'storeInvoice'])->middleware('permission:purchasing.manage')->whereUuid($b);
            Route::get('/branches/{branch}/supplier-invoices/{invoice}', [$p, 'showInvoice'])->middleware('permission:purchasing.view')->whereUuid([$b, 'invoice']);
            Route::post('/branches/{branch}/supplier-invoices/{invoice}/payments', [$p, 'payInvoice'])->middleware('permission:purchasing.pay')->whereUuid([$b, 'invoice']);
            Route::post('/branches/{branch}/supplier-invoices/{invoice}/cancel', [$p, 'cancelInvoice'])->middleware('permission:purchasing.manage')->whereUuid([$b, 'invoice']);
            Route::get('/branches/{branch}/supplier-returns', [$p, 'returns'])->middleware('permission:purchasing.view')->whereUuid($b);
            Route::post('/branches/{branch}/supplier-returns', [$p, 'storeReturn'])->middleware('permission:purchasing.receive')->whereUuid($b);

            // M11d inventory+ (docs/m11-spec.md decision 5, slice d): transfers, production, expiry, usage variance, movement report.
            $f = StockFlowController::class;
            Route::get('/branches/{branch}/stock/transfers', [$f, 'transfers'])->middleware('permission:inventory.view')->whereUuid($b);
            Route::post('/branches/{branch}/stock/transfers', [$f, 'storeTransfer'])->middleware('permission:inventory.transfer')->whereUuid($b);
            Route::get('/branches/{branch}/stock/transfers/{transfer}', [$f, 'showTransfer'])->middleware('permission:inventory.view')->whereUuid([$b, 'transfer']);
            Route::post('/branches/{branch}/stock/transfers/{transfer}/receive', [$f, 'receiveTransfer'])->middleware('permission:inventory.transfer')->whereUuid([$b, 'transfer']);
            Route::post('/branches/{branch}/stock/transfers/{transfer}/cancel', [$f, 'cancelTransfer'])->middleware('permission:inventory.transfer')->whereUuid([$b, 'transfer']);
            Route::get('/branches/{branch}/stock/production', [$f, 'production'])->middleware('permission:inventory.view')->whereUuid($b);
            Route::post('/branches/{branch}/stock/production', [$f, 'storeProduction'])->middleware('permission:inventory.production')->whereUuid($b);
            Route::get('/branches/{branch}/stock/production/{record}', [$f, 'showProduction'])->middleware('permission:inventory.view')->whereUuid([$b, 'record']);
            Route::get('/branches/{branch}/stock/expiring', [$f, 'expiring'])->middleware('permission:inventory.view')->whereUuid($b);
            Route::get('/branches/{branch}/stock/usage-variance', [$f, 'usageVariance'])->middleware('permission:inventory.view')->whereUuid($b);
            Route::get('/branches/{branch}/stock/movement-report', [$f, 'movementReport'])->middleware('permission:inventory.view')->whereUuid($b);
        });

        // M10b QR table ordering, staff side (docs/m10b-ui.md §6). Branch scope is checked in QrController.
        Route::middleware('module:qr')->group(function () use ($b) {
            Route::get('/branches/{branch}/qr/settings', [QrController::class, 'settings'])->middleware('permission:qr.manage')->whereUuid($b);
            Route::patch('/branches/{branch}/qr/settings', [QrController::class, 'updateSettings'])->middleware('permission:qr.manage')->whereUuid($b);
            Route::get('/branches/{branch}/qr/tokens', [QrController::class, 'tokens'])->middleware('permission:qr.manage')->whereUuid($b);
            Route::post('/branches/{branch}/qr/tokens', [QrController::class, 'store'])->middleware('permission:qr.manage')->whereUuid($b);
            Route::post('/branches/{branch}/qr/tokens/{token}/rotate', [QrController::class, 'rotate'])->middleware('permission:qr.manage')->whereUuid([$b, 'token']);
            Route::post('/branches/{branch}/qr/tokens/{token}/deactivate', [QrController::class, 'deactivate'])->middleware('permission:qr.manage')->whereUuid([$b, 'token']);
            Route::get('/branches/{branch}/qr/inbox', [QrController::class, 'inbox'])->middleware('permission:qr.approve')->whereUuid($b);
            Route::post('/branches/{branch}/qr/inbox/{line}/approve', [QrController::class, 'approveLine'])->middleware('permission:qr.approve')->whereUuid([$b, 'line']);
            Route::post('/branches/{branch}/qr/inbox/{line}/reject', [QrController::class, 'rejectLine'])->middleware('permission:qr.approve')->whereUuid([$b, 'line']);
            Route::post('/branches/{branch}/qr-orders/{qrOrder}/approve', [QrController::class, 'approve'])->middleware('permission:qr.approve')->whereUuid([$b, 'qrOrder']);
            Route::post('/branches/{branch}/qr-orders/{qrOrder}/reject', [QrController::class, 'reject'])->middleware('permission:qr.approve')->whereUuid([$b, 'qrOrder']);
            Route::get('/branches/{branch}/qr/requests', [QrController::class, 'requests'])->middleware('permission:qr.approve')->whereUuid($b);
            Route::post('/branches/{branch}/qr/requests/{serviceRequest}/acknowledge', [QrController::class, 'acknowledge'])->middleware('permission:qr.approve')->whereUuid([$b, 'serviceRequest']);
            Route::post('/branches/{branch}/qr/requests/{serviceRequest}/dismiss', [QrController::class, 'dismiss'])->middleware('permission:qr.approve')->whereUuid([$b, 'serviceRequest']);
            Route::post('/branches/{branch}/orders/{order}/qr-session/close', [QrController::class, 'closeSessions'])->middleware('permission:qr.approve')->whereUuid([$b, 'order']);
        });

        // M13a reservations and waitlist (docs/m13-spec.md §a). Branch scope checked in the controllers.
        Route::middleware('module:reservations')->group(function () {
            Route::get('/branches/{branch}/reservations', [ReservationController::class, 'index'])->middleware('permission:reservations.view')->whereUuid('branch');
            Route::post('/branches/{branch}/reservations', [ReservationController::class, 'store'])->middleware('permission:reservations.manage')->whereUuid('branch');
            Route::get('/branches/{branch}/reservations/{reservation}', [ReservationController::class, 'show'])->middleware('permission:reservations.view')->whereUuid(['branch', 'reservation']);
            Route::patch('/branches/{branch}/reservations/{reservation}', [ReservationController::class, 'update'])->middleware('permission:reservations.manage')->whereUuid(['branch', 'reservation']);
            Route::post('/branches/{branch}/reservations/{reservation}/status', [ReservationController::class, 'status'])->middleware('permission:reservations.manage')->whereUuid(['branch', 'reservation']);
            Route::get('/branches/{branch}/waitlist', [WaitlistController::class, 'index'])->middleware('permission:reservations.view')->whereUuid('branch');
            Route::post('/branches/{branch}/waitlist', [WaitlistController::class, 'store'])->middleware('permission:reservations.manage')->whereUuid('branch');
            Route::post('/branches/{branch}/waitlist/{entry}/status', [WaitlistController::class, 'status'])->middleware('permission:reservations.manage')->whereUuid(['branch', 'entry']);
        });

        // M13c kiosk (docs/m13-spec.md §c). Branch scope checked in the controller.
        Route::middleware('module:kiosk')->group(function () {
            $c = KioskController::class;
            Route::get('/branches/{branch}/kiosks', [$c, 'index'])->middleware('permission:kiosk.manage')->whereUuid('branch');
            Route::post('/branches/{branch}/kiosks', [$c, 'store'])->middleware('permission:kiosk.manage')->whereUuid('branch');
            Route::patch('/branches/{branch}/kiosks/{kiosk}', [$c, 'update'])->middleware('permission:kiosk.manage')->whereUuid(['branch', 'kiosk']);
            Route::post('/branches/{branch}/kiosks/{kiosk}/pair', [$c, 'pair'])->middleware('permission:kiosk.manage')->whereUuid(['branch', 'kiosk']);
            Route::get('/branches/{branch}/kiosk/settings', [$c, 'settings'])->middleware('permission:kiosk.manage')->whereUuid('branch');
            Route::put('/branches/{branch}/kiosk/settings', [$c, 'updateSettings'])->middleware('permission:kiosk.manage')->whereUuid('branch');
        });

        // M13b online ordering (docs/m13-spec.md §b). Branch scope checked in the controller.
        Route::middleware('module:online_ordering')->group(function () {
            $c = OnlineController::class;
            Route::get('/branches/{branch}/online/settings', [$c, 'settings'])->middleware('permission:online.view')->whereUuid('branch');
            Route::put('/branches/{branch}/online/settings', [$c, 'updateSettings'])->middleware('permission:online.manage')->whereUuid('branch');
            Route::get('/branches/{branch}/online/zones', [$c, 'zones'])->middleware('permission:online.view')->whereUuid('branch');
            Route::post('/branches/{branch}/online/zones', [$c, 'storeZone'])->middleware('permission:online.manage')->whereUuid('branch');
            Route::patch('/branches/{branch}/online/zones/{zone}', [$c, 'updateZone'])->middleware('permission:online.manage')->whereUuid(['branch', 'zone']);
            Route::get('/branches/{branch}/online/orders', [$c, 'orders'])->middleware('permission:online.orders')->whereUuid('branch');
            Route::get('/branches/{branch}/online/orders/{order}', [$c, 'show'])->middleware('permission:online.orders')->whereUuid(['branch', 'order']);
            Route::post('/branches/{branch}/online/orders/{order}/status', [$c, 'status'])->middleware('permission:online.orders')->whereUuid(['branch', 'order']);
            Route::put('/branches/{branch}/online/orders/{order}/rider', [$c, 'rider'])->middleware('permission:online.orders')->whereUuid(['branch', 'order']);
        });

        // M12b staff (docs/m12-spec.md §b). Part of foundation (no separate licence module); branch scope checked in the controllers.
        Route::get('/employees', [EmployeeController::class, 'index'])->middleware('permission:staff.manage');
        Route::post('/employees', [EmployeeController::class, 'store'])->middleware('permission:staff.manage');
        Route::get('/employees/{employee}', [EmployeeController::class, 'show'])->middleware('permission:staff.manage')->whereUuid('employee');
        Route::patch('/employees/{employee}', [EmployeeController::class, 'update'])->middleware('permission:staff.manage')->whereUuid('employee');
        Route::put('/employees/{employee}/pin', [EmployeeController::class, 'pin'])->middleware('permission:staff.manage')->whereUuid('employee');
        Route::get('/branches/{branch}/rota', [RotaController::class, 'index'])->middleware('permission:rota.manage')->whereUuid('branch');
        Route::post('/branches/{branch}/rota', [RotaController::class, 'store'])->middleware('permission:rota.manage')->whereUuid('branch');
        Route::post('/branches/{branch}/rota/publish', [RotaController::class, 'publish'])->middleware('permission:rota.manage')->whereUuid('branch');
        Route::put('/branches/{branch}/rota/{shift}', [RotaController::class, 'update'])->middleware('permission:rota.manage')->whereUuid(['branch', 'shift']);
        Route::delete('/branches/{branch}/rota/{shift}', [RotaController::class, 'destroy'])->middleware('permission:rota.manage')->whereUuid(['branch', 'shift']);
        Route::post('/branches/{branch}/attendance/clock', [AttendanceController::class, 'clock'])->middleware('permission:attendance.clock')->whereUuid('branch');
        Route::get('/branches/{branch}/attendance', [AttendanceController::class, 'index'])->middleware('permission:attendance.manage')->whereUuid('branch');
        Route::post('/branches/{branch}/attendance', [AttendanceController::class, 'store'])->middleware('permission:attendance.manage')->whereUuid('branch');
        Route::patch('/branches/{branch}/attendance/{record}', [AttendanceController::class, 'update'])->middleware('permission:attendance.manage')->whereUuid(['branch', 'record']);
        Route::get('/branches/{branch}/timesheet', [AttendanceController::class, 'timesheet'])->middleware('permission:attendance.manage')->whereUuid('branch');
        Route::get('/branches/{branch}/payroll-export', [StaffReportController::class, 'payroll'])->middleware(['permission:attendance.manage', 'permission:staff.pay.view'])->whereUuid('branch');

        // M12c finance (docs/m12-spec.md §c). Part of foundation (no finance licence module); branch/business scope checked in the controllers.
        Route::get('/finance/expense-categories', [ExpenseController::class, 'categories'])->middleware('permission:finance.view');
        Route::post('/finance/expense-categories', [ExpenseController::class, 'storeCategory'])->middleware('permission:expenses.manage');
        Route::patch('/finance/expense-categories/{category}', [ExpenseController::class, 'updateCategory'])->middleware('permission:expenses.manage')->whereUuid('category');
        Route::get('/branches/{branch}/expenses', [ExpenseController::class, 'index'])->middleware('permission:finance.view')->whereUuid('branch');
        Route::post('/branches/{branch}/expenses', [ExpenseController::class, 'store'])->middleware('permission:expenses.manage')->whereUuid('branch');
        Route::post('/branches/{branch}/expenses/{expense}/decision', [ExpenseController::class, 'decide'])->middleware('permission:expenses.approve')->whereUuid(['branch', 'expense']);
        Route::post('/branches/{branch}/expenses/{expense}/void', [ExpenseController::class, 'void'])->middleware('permission:expenses.manage')->whereUuid(['branch', 'expense']);
        Route::get('/branches/{branch}/expenses/{expense}/receipt', [ExpenseController::class, 'receipt'])->middleware('permission:finance.view')->whereUuid(['branch', 'expense']);
        Route::get('/branches/{branch}/petty-cash', [ExpenseController::class, 'pettyCash'])->middleware('permission:finance.view')->whereUuid('branch');
        Route::post('/branches/{branch}/petty-cash', [ExpenseController::class, 'pettyCashMove'])->middleware('permission:expenses.manage')->whereUuid('branch');
        Route::get('/branches/{branch}/reconciliation', [FinanceController::class, 'reconciliation'])->middleware('permission:finance.view')->whereUuid('branch');
        Route::put('/branches/{branch}/reconciliation/{date}/{method}', [FinanceController::class, 'reconcile'])->middleware('permission:finance.reconcile')
            ->whereUuid('branch')->where(['date' => '\d{4}-\d{2}-\d{2}', 'method' => 'cash|card']);
        Route::get('/finance/tax-summary', [FinanceController::class, 'taxSummary'])->middleware('permission:finance.view');
        Route::get('/branches/{branch}/finance/journal', [FinanceController::class, 'journal'])->middleware('permission:finance.export')->whereUuid('branch');
        Route::get('/finance/account-mappings', [FinanceController::class, 'mappings'])->middleware('permission:finance.view');
        Route::put('/finance/account-mappings', [FinanceController::class, 'saveMappings'])->middleware('permission:finance.export');
        Route::put('/branches/{branch}/finance/settings', [FinanceController::class, 'settings'])->middleware('permission:finance.close')->whereUuid('branch');
        Route::get('/branches/{branch}/finance/day-close', [FinanceController::class, 'closes'])->middleware('permission:finance.view')->whereUuid('branch');
        Route::post('/branches/{branch}/finance/day-close', [FinanceController::class, 'closeDay'])->middleware('permission:finance.close')->whereUuid('branch');
        Route::post('/branches/{branch}/finance/day-close/{date}/reopen', [FinanceController::class, 'reopenDay'])->middleware('permission:finance.reopen')
            ->whereUuid('branch')->where('date', '\d{4}-\d{2}-\d{2}');
        Route::get('/finance/month-close', [FinanceController::class, 'monthCloses'])->middleware('permission:finance.view');
        Route::post('/finance/month-close', [FinanceController::class, 'closeMonth'])->middleware('permission:finance.close');
        Route::post('/finance/month-close/{month}/reopen', [FinanceController::class, 'reopenMonth'])->middleware('permission:finance.reopen')->where('month', '\d{4}-\d{2}');

        // M8 customers (docs/m8-spec.md). Business is resolved from the caller's grants in CustomerController.
        Route::middleware('module:customers')->group(function () {
            Route::get('/customers', [CustomerController::class, 'index'])->middleware('permission:customers.view');
            Route::post('/customers', [CustomerController::class, 'store'])->middleware('permission:customers.manage');
            Route::get('/customers/{customer}', [CustomerController::class, 'show'])->middleware('permission:customers.view')->whereUuid('customer');
            Route::patch('/customers/{customer}', [CustomerController::class, 'update'])->middleware('permission:customers.manage')->whereUuid('customer');
            Route::put('/customers/{customer}/consent', [CustomerController::class, 'consent'])->middleware('permission:customers.manage')->whereUuid('customer');
            Route::post('/customers/{customer}/anonymise', [CustomerController::class, 'anonymise'])->middleware('permission:customers.erase')->whereUuid('customer');

            // M12a customers & loyalty (docs/m12-spec.md §a). Business from grants; feedback is branch-scoped.
            Route::get('/customers/{customer}/notes', [CustomerNoteController::class, 'index'])->middleware('permission:customers.view')->whereUuid('customer');
            Route::post('/customers/{customer}/notes', [CustomerNoteController::class, 'store'])->middleware('permission:customers.manage')->whereUuid('customer');
            Route::delete('/customers/{customer}/notes/{note}', [CustomerNoteController::class, 'destroy'])->middleware('permission:customers.manage')->whereUuid(['customer', 'note']);
            Route::get('/customers/{customer}/loyalty', [LoyaltyController::class, 'ledger'])->middleware('permission:customers.view')->whereUuid('customer');
            Route::post('/customers/{customer}/loyalty/adjust', [LoyaltyController::class, 'adjust'])->middleware('permission:loyalty.manage')->whereUuid('customer');
            Route::get('/loyalty/program', [LoyaltyController::class, 'showProgram'])->middleware('permission:customers.view');
            Route::put('/loyalty/program', [LoyaltyController::class, 'updateProgram'])->middleware('permission:loyalty.manage');
            Route::get('/customer-feedback', [FeedbackController::class, 'index'])->middleware('permission:customers.feedback');
            Route::post('/customer-feedback', [FeedbackController::class, 'store'])->middleware('permission:customers.feedback');
            Route::post('/customer-feedback/{feedback}/resolve', [FeedbackController::class, 'resolve'])->middleware('permission:customers.feedback')->whereUuid('feedback');
            Route::get('/customer-segments', [SegmentController::class, 'index'])->middleware('permission:customers.view');
            Route::post('/customer-segments', [SegmentController::class, 'store'])->middleware('permission:customers.campaigns');
            Route::put('/customer-segments/{segment}', [SegmentController::class, 'update'])->middleware('permission:customers.campaigns')->whereUuid('segment');
            Route::delete('/customer-segments/{segment}', [SegmentController::class, 'destroy'])->middleware('permission:customers.campaigns')->whereUuid('segment');
            Route::get('/customer-segments/{segment}/customers', [SegmentController::class, 'customers'])->middleware('permission:customers.view')->whereUuid('segment');
            Route::get('/customer-segments/{segment}/export', [SegmentController::class, 'export'])->middleware('permission:customers.campaigns')->whereUuid('segment');
        });

        // M8 reports and dashboard (docs/m8-spec.md). Branch scope is checked in ReportScope; reports never write.
        Route::middleware('module:reports')->group(function () {
            Route::middleware('permission:reports.view')->group(function () {
                foreach (['sales-summary' => 'salesSummary', 'sales-by-item' => 'salesByItem', 'sales-by-category' => 'salesByCategory',
                    'sales-by-hour' => 'salesByHour', 'payments' => 'payments', 'tax' => 'tax', 'voids-refunds' => 'voidsRefunds',
                    'cashiers' => 'cashiers', 'stock' => 'stock'] as $path => $method) {
                    Route::get("/reports/{$path}", [ReportController::class, $method]);
                }
            });
            // M14a analytics (docs/m14-spec.md "a. API").
            Route::middleware('permission:reports.view')->group(function () {
                Route::get('/reports/sales-by-channel', [AnalyticsController::class, 'salesByChannel']);
                Route::get('/reports/peak-hours', [AnalyticsController::class, 'peakHours']);
                Route::get('/reports/aov-trend', [AnalyticsController::class, 'aovTrend']);
                Route::get('/reports/estimates', [AnalyticsController::class, 'estimates']);
            });
            Route::get('/reports/branch-comparison', [AnalyticsController::class, 'branchComparison'])->middleware('permission:reports.compare');
            Route::get('/dashboard/consolidated', [AnalyticsController::class, 'consolidated'])->middleware(['permission:reports.compare', 'permission:dashboard.view']);
            Route::get('/reports/staff-performance', [StaffReportController::class, 'performance'])->middleware('permission:reports.view');
            Route::get('/dashboard', [DashboardController::class, 'show'])->middleware('permission:dashboard.view');
            Route::get('/dashboard/branches', [DashboardController::class, 'branches'])->middleware('permission:dashboard.view');
        });
    });
});
