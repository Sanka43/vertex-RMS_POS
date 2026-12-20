<?php

namespace App\Core\Platform;

use App\Core\Http\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Route middleware `platform.permission:<code>` for /api/v1/platform routes. */
class RequirePlatformPermission
{
    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $user = $request->user('platform');

        if (! $user instanceof PlatformUser || ! $user->holds($permission)) {
            return ApiResponse::error('forbidden', 'You do not have permission to do this.', 403);
        }

        return $next($request);
    }
}
