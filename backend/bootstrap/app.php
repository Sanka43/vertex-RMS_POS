<?php

use App\Core\Authorization\RequirePermission;
use App\Core\Http\ApiResponse;
use App\Core\Http\AssignRequestId;
use App\Core\Licensing\RequireModule;
use App\Core\Platform\RequirePlatformPermission;
use App\Core\Tenant\ResolveTenant;
use App\Modules\Integrations\PublicApiController;
use App\Modules\Integrations\PublicApiGuard;
use App\Modules\Kiosk\PublicKioskController;
use App\Modules\Online\PublicOnlineController;
use App\Modules\Qr\GuardPublicQr;
use App\Modules\Qr\PublicQrController;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api/v1',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // M10b public QR routes (docs/m10b-security.md): no Sanctum, tenant first, then the QR guard.
        then: function () {
            Route::prefix('api/public/qr')->middleware(['api', 'tenant', GuardPublicQr::class])
                ->group(function () {
                    $c = PublicQrController::class;
                    Route::get('/session/orders', [$c, 'status']);
                    Route::post('/session/requests', [$c, 'request']);
                    Route::get('/{token}', [$c, 'scan'])->where('token', '[^/]+');
                    Route::post('/{token}/orders', [$c, 'submit'])->where('token', '[^/]+');
                });
            // M13b public online store (docs/m13-spec.md §b decision 3): same guard, licence `online_ordering`.
            Route::prefix('api/public/online')->middleware(['api', 'tenant', GuardPublicQr::class.':online_ordering'])
                ->group(function () {
                    $c = PublicOnlineController::class;
                    Route::get('/track/{token}', [$c, 'track'])->where('token', '[A-Za-z0-9]{1,100}');
                    Route::get('/{slug}', [$c, 'store'])->where('slug', '[a-z0-9-]{1,60}');
                    Route::post('/{slug}/quote', [$c, 'quote'])->where('slug', '[a-z0-9-]{1,60}');
                    Route::post('/{slug}/orders', [$c, 'order'])->where('slug', '[a-z0-9-]{1,60}');
                });
            // M13c kiosk device API (docs/m13-spec.md §c): same guard, licence `kiosk`; the device sends X-Kiosk-Token.
            Route::prefix('api/public/kiosk')->middleware(['api', 'tenant', GuardPublicQr::class.':kiosk'])
                ->group(function () {
                    $c = PublicKioskController::class;
                    Route::get('/menu', [$c, 'menu']);
                    Route::post('/quote', [$c, 'quote']);
                    Route::post('/orders', [$c, 'order']);
                });
            // M14b public API v1 (docs/m14-spec.md "b. API"): API key per request, read-only scopes, plan quotas.
            Route::prefix('api/public/v1')->middleware(['api', 'tenant'])
                ->group(function () {
                    $c = PublicApiController::class;
                    $g = PublicApiGuard::class;
                    Route::get('/orders', [$c, 'orders'])->middleware("{$g}:orders.read");
                    Route::get('/orders/{order}', [$c, 'show'])->middleware("{$g}:orders.read")->whereUuid('order');
                    Route::get('/menu', [$c, 'menu'])->middleware("{$g}:menu.read");
                    Route::get('/sales', [$c, 'sales'])->middleware("{$g}:sales.read");
                });
        },
    )
    // M5: POST /api/v1/broadcasting/auth, tenant first (X-Tenant), then the Sanctum token.
    ->withBroadcasting(__DIR__.'/../routes/channels.php', ['prefix' => 'api/v1', 'middleware' => ['api', 'tenant', 'auth:sanctum']])
    ->withCommands([__DIR__.'/../app/Core/Console'])
    ->withMiddleware(function (Middleware $middleware): void {
        // X-Forwarded-* counts only from config('trustedproxy.proxies') (TRUSTED_PROXIES): Laravel's global TrustProxies
        // reads it on each request. Never call trustProxies() here: config is not loaded yet, and env() is empty once cached.
        $middleware->api(prepend: [AssignRequestId::class]);
        $middleware->alias(['tenant' => ResolveTenant::class, 'module' => RequireModule::class, 'permission' => RequirePermission::class, 'platform.permission' => RequirePlatformPermission::class]);
        // Tenant DB must be connected before auth looks up the token/user or routes bind models.
        $middleware->prependToPriorityList(before: AuthenticatesRequests::class, prepend: ResolveTenant::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // One error shape, and never SQL, stack traces or credentials.
        $exceptions->render(function (Throwable $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            if ($e instanceof HttpResponseException) {
                return $e->getResponse(); // already in our shape, e.g. a rate limiter's own answer
            }

            if ($e instanceof ValidationException) {
                return ApiResponse::error('validation_failed', 'The given data was invalid.', 422, $e->errors());
            }

            if ($e instanceof AuthenticationException) {
                return ApiResponse::error('unauthenticated', 'Please sign in.', 401);
            }

            if ($e instanceof HttpExceptionInterface) {
                $status = $e->getStatusCode();
                $code = [403 => 'forbidden', 404 => 'not_found', 405 => 'method_not_allowed', 429 => 'too_many_requests'][$status] ?? 'http_error';

                return ApiResponse::error($code, Response::$statusTexts[$status] ?? 'Error', $status);
            }

            return ApiResponse::error('server_error', 'Something went wrong.', 500);
        });
    })->create();
