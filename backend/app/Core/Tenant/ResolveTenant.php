<?php

namespace App\Core\Tenant;

use App\Core\Http\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Picks the tenant from the X-Tenant header, otherwise from a verified domain. */
class ResolveTenant
{
    public function __construct(private TenantManager $tenants) {}

    public function handle(Request $request, Closure $next): Response
    {
        $slug = $request->header(config('rms.tenant_header'));

        $tenant = $slug
            ? Tenant::query()->where('slug', $slug)->first()
            : Tenant::query()->whereHas('domains', fn ($q) => $q->where('domain', $request->getHost())->whereNotNull('verified_at'))->first();

        if (! $tenant || $tenant->status === TenantStatus::Cancelled) {
            return ApiResponse::error('tenant_not_found', 'Unknown restaurant account.', 404);
        }

        if ($tenant->status !== TenantStatus::Active) {
            return ApiResponse::error('tenant_unavailable', "This account is {$tenant->status->value}.", 403);
        }

        $this->tenants->connect($tenant);

        try {
            return $next($request);
        } finally {
            $this->tenants->disconnect();
        }
    }
}
