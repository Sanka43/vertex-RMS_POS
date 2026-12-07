<?php

namespace App\Core\Licensing;

use App\Core\Http\ApiResponse;
use App\Core\Tenant\TenantManager;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Route middleware `module:<code>`. Must run after ResolveTenant. */
class RequireModule
{
    public function __construct(private TenantManager $tenants, private Entitlements $entitlements) {}

    public function handle(Request $request, Closure $next, string $module): Response
    {
        $tenant = $this->tenants->current();

        if (! $tenant || ! $this->entitlements->allows($tenant, $module)) {
            return ApiResponse::error('module_not_licensed', 'This feature is not included in your plan.', 403);
        }

        return $next($request);
    }
}
