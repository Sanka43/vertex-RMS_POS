<?php

namespace App\Providers;

use App\Core\Authentication\PersonalAccessToken;
use App\Core\Backup\DatabaseLock;
use App\Core\Http\ApiResponse;
use App\Core\Platform\PlatformAudit;
use App\Core\Platform\PlatformGuard;
use App\Core\Tenant\TenantManager;
use App\Modules\Integrations\LogSmsDriver;
use App\Modules\Integrations\SmsDriver;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Scoped, so each request or queued job starts with no tenant.
        $this->app->scoped(TenantManager::class);
        // One instance, so a backup taken inside a restore sees that its lock is already held.
        $this->app->singleton(DatabaseLock::class);
        // M14b: SMS has only the `log` driver until a provider is chosen (open question 1).
        $this->app->bind(SmsDriver::class, fn () => match (config('rms.sms_driver', 'log')) {
            default => new LogSmsDriver,
        });
    }

    public function boot(): void
    {
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        // A disabled account loses access immediately, not when its token expires.
        Sanctum::authenticateAccessTokensUsing(
            fn ($token, bool $isValid) => $isValid && $token->tokenable?->status === 'active'
        );

        // Offline sync push: 30 batches a minute per user and tenant (docs/m6-spec.md).
        RateLimiter::for('sync-push', fn (Request $request) => Limit::perMinute(30)->by(implode('|', [
            'sync-push', $request->header('X-Tenant', $request->getHost()), $request->user()?->id ?? $request->ip(),
        ])));

        // M8 platform console: own guard on the control DB; 5 logins/min per IP+email.
        Auth::viaRequest('platform-token', new PlatformGuard);
        // Own counter so the group's throttle:120,1 cannot use up the import budget (M10c c6).
        RateLimiter::for('menu-import', fn (Request $request) => Limit::perMinute(20)->by(implode('|', [
            'menu-import', app(TenantManager::class)->current()?->getKey() ?? 'no-tenant', $request->user()?->id ?? $request->ip(),
        ])));

        RateLimiter::for('platform-login', function (Request $request) {
            $email = $request->input('email');
            $refuse = fn (string $limit) => function (Request $request, array $headers) use ($limit) {
                PlatformAudit::loginThrottled($request, $limit, (int) ($headers['Retry-After'] ?? 60));

                return ApiResponse::error('too_many_requests', 'Too Many Requests', 429)->withHeaders($headers);
            };

            return [
                Limit::perMinute(5)->by('platform|'.(is_string($email) ? Str::lower($email) : '').'|'.$request->ip())->response($refuse('email')),
                Limit::perMinute(20)->by('platform-ip|'.$request->ip())->response($refuse('ip')),
            ];
        });

        RateLimiter::for('login', function (Request $request) {
            $tenant = $request->header('X-Tenant', $request->getHost());

            return [
                Limit::perMinute(5)->by(implode('|', [$tenant, Str::lower((string) $request->input('email')), $request->ip()])),
                // Caps email spraying from one address, whatever emails it tries.
                Limit::perMinute(20)->by(implode('|', ['ip', $tenant, $request->ip()])),
            ];
        });
    }
}
