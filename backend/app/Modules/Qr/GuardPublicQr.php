<?php

namespace App\Modules\Qr;

use App\Core\Http\ApiResponse;
use App\Core\Licensing\Entitlements;
use App\Core\Tenant\TenantManager;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Public QR guard (docs/m10b-security.md §8): runs after ResolveTenant. The plan must include `qr` (423 qr_not_licensed).
 * Writes need an Origin equal to the app URL or to the tenant's verified domain (403) and a JSON body (415).
 */
class GuardPublicQr
{
    public function __construct(private TenantManager $tenants, private Entitlements $entitlements) {}

    /** M13c: `:kiosk` guards the kiosk API (423 kiosk_not_licensed). M13b: also guards the public online store with `GuardPublicQr::class.':online_ordering'` (423 online_not_licensed). */
    public function handle(Request $request, Closure $next, string $module = 'qr'): Response
    {
        $tenant = $this->tenants->current();
        if (! $tenant || ! $this->entitlements->allows($tenant, $module)) {
            return match ($module) {
                'qr' => ApiResponse::error('qr_not_licensed', 'Ordering from your phone is not available here. Please order with staff.', 423),
                'kiosk' => ApiResponse::error('kiosk_not_licensed', 'This kiosk is not available. Please order at the counter.', 423),
                default => ApiResponse::error('online_not_licensed', 'Online ordering is not available here.', 423),
            };
        }

        if (! $request->isMethodSafe()) {
            if (! $this->originAllowed($request, $tenant)) {
                return ApiResponse::error('forbidden', 'This request was refused.', 403);
            }
            if (! $request->isJson()) {
                return ApiResponse::error('unsupported_media_type', 'Send JSON.', 415);
            }
        }

        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }

    private function originAllowed(Request $request, $tenant): bool
    {
        $origin = $request->headers->get('Origin');
        if (! is_string($origin) || $origin === '' || $origin === 'null') {
            return false;
        }
        if ($origin === self::originOf((string) config('app.url'))) {
            return true;
        }
        // QR_ALLOWED_ORIGINS: extra exact origins, comma-separated (dev: the Vite server).
        $extra = array_filter(array_map(fn ($o) => self::originOf(trim($o)), (array) config('rms.qr_allowed_origins')));
        if (in_array(self::originOf($origin), $extra, true) && $origin === self::originOf($origin)) {
            return true;
        }
        $host = parse_url($origin, PHP_URL_HOST);

        return is_string($host) && $origin === self::originOf($origin) && $host === $request->getHost()
            && $tenant->domains()->where('domain', $host)->whereNotNull('verified_at')->exists();
    }

    private static function originOf(string $url): ?string
    {
        $p = parse_url($url);
        if (! isset($p['scheme'], $p['host'])) {
            return null;
        }

        return strtolower($p['scheme']).'://'.strtolower($p['host']).(isset($p['port']) ? ':'.$p['port'] : '');
    }
}
