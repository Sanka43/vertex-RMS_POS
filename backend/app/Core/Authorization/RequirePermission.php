<?php

namespace App\Core\Authorization;

use App\Core\Http\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware `permission:<code>`: the user holds it somewhere.
 * Controllers still check the specific business or branch.
 */
class RequirePermission
{
    public function __construct(private Access $access) {}

    public function handle(Request $request, Closure $next, string $permission): Response
    {
        if (! $this->access->holdsAnywhere($request->user(), $permission)) {
            return ApiResponse::error('forbidden', 'You do not have permission to do this.', 403);
        }

        return $next($request);
    }
}
