<?php

namespace App\Core\Http;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class AssignRequestId
{
    public function handle(Request $request, Closure $next): Response
    {
        $id = (string) Str::uuid7();
        Context::add('request_id', $id); // also attached to every log line

        $response = $next($request);
        $response->headers->set('X-Request-Id', $id);

        return $response;
    }
}
