<?php

namespace App\Modules\Integrations;

use App\Core\Http\ApiResponse;
use App\Core\Tenant\TenantManager;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * /api/public/v1 guard, after ResolveTenant: `Authorization: Bearer rms_…` (no Sanctum). Unknown/revoked key → 401 (failures from
 * one IP throttled, not logged: review M1); missing scope → 403; 60/min per key and the plan's daily quota per tenant (review L3) → 429 with Retry-After. Limiter keys carry the tenant id.
 */
class PublicApiGuard
{
    public function __construct(private TenantManager $tenants) {}

    public function handle(Request $request, Closure $next, string $scope): Response
    {
        $tenant = $this->tenants->current();
        $ipKey = 'pubapi-401:'.$tenant->id.':'.$request->ip();
        if (RateLimiter::tooManyAttempts($ipKey, 20)) {
            return $this->tooMany(RateLimiter::availableIn($ipKey));
        }
        $key = ApiKeys::find($request->bearerToken());
        if (! $key) {
            RateLimiter::hit($ipKey, 600);
            // Review M1: anonymous 401s never reach integration_logs, health or owner alerts (anyone can send them); the per-IP
            // limiter above caps them. Failures by a valid key (quota) still count.

            return ApiResponse::error('unauthenticated', 'A valid API key is required.', 401);
        }
        if (! in_array($scope, json_decode($key->scopes, true), true)) {
            return ApiResponse::error('forbidden', "This key does not have the {$scope} scope.", 403);
        }

        $minute = 'pubapi-min:'.$tenant->id.':'.$key->id;
        $dayKey = 'pubapi-day:'.$tenant->id.':'.now('UTC')->format('Ymd');
        $daily = ApiKeys::dailyLimit($tenant);
        if (RateLimiter::tooManyAttempts($minute, ApiKeys::PER_MINUTE)) {
            return $this->tooMany(RateLimiter::availableIn($minute));
        }
        if (RateLimiter::tooManyAttempts($dayKey, $daily)) {
            IntegrationLog::record('public_api', $key->prefix, 'quota', false, 'Daily quota reached');

            return $this->tooMany((int) now('UTC')->diffInSeconds(now('UTC')->addDay()->startOfDay()), 'Daily API quota reached.');
        }
        RateLimiter::hit($minute, 60);
        RateLimiter::hit($dayKey, 86400);
        DB::connection('tenant')->table('api_keys')->where('id', $key->id)->update(['last_used_at' => now()]);
        $request->attributes->set('api_key', $key);

        $response = $next($request);
        $response->headers->set('X-RateLimit-Limit', (string) $daily);
        $response->headers->set('X-RateLimit-Remaining', (string) max(0, $daily - RateLimiter::attempts($dayKey)));
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    private function tooMany(int $wait, string $message = 'Too many requests.'): Response
    {
        return ApiResponse::error('rate_limited', $message, 429)->withHeaders(['Retry-After' => (string) max(1, $wait)]);
    }
}
