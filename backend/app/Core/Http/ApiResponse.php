<?php

namespace App\Core\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Context;

class ApiResponse
{
    public static function ok(mixed $data = null, string $message = 'OK', int $status = 200, array $meta = []): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => $data,
            'meta' => $meta + ['request_id' => Context::get('request_id')],
        ], $status);
    }

    public static function error(string $code, string $message, int $status, array $details = []): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'error' => ['code' => $code] + ($details ? ['details' => $details] : []),
            'meta' => ['request_id' => Context::get('request_id')],
        ], $status);
    }
}
