<?php

namespace App\Modules\Pos;

use App\Core\Http\ApiResponse;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * D16/D25: `Idempotency-Key` on POST order, payment and refund.
 * Same user + key within 24h: same body → the first response again; different body or route → 409 idempotency_key_reused.
 * Only successful responses are stored, in the same transaction as the write.
 */
class Idempotency
{
    public const HOURS = 24;

    public function run(Request $request, string $route, Closure $write): JsonResponse
    {
        $key = $request->header('Idempotency-Key');
        if ($key === null) {
            return DB::connection('tenant')->transaction($write);
        }
        if (! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $key)) {
            throw ValidationException::withMessages(['Idempotency-Key' => 'The Idempotency-Key header must be a UUID.']);
        }
        $key = strtolower($key);
        $hash = hash('sha256', json_encode(self::canonical($request->all())));

        if ($replay = $this->replay($request, $key, $route, $hash)) {
            return $replay;
        }
        // An expired key not purged yet would hit the (user_id, key) primary key and turn into a 500: drop it first.
        DB::connection('tenant')->table('idempotency_keys')->where('user_id', $request->user()->id)->where('key', $key)
            ->where('created_at', '<=', now()->subHours(self::HOURS))->delete();

        try {
            return DB::connection('tenant')->transaction(function () use ($request, $key, $route, $hash, $write) {
                $response = $write();
                if ($response->isSuccessful()) {
                    DB::connection('tenant')->table('idempotency_keys')->insert([
                        'user_id' => $request->user()->id, 'key' => $key, 'route' => $route, 'request_hash' => $hash,
                        'response_status' => $response->getStatusCode(), 'response_body' => $response->getContent(), 'created_at' => now(),
                    ]);
                }

                return $response;
            });
        } catch (UniqueConstraintViolationException $e) {
            // A parallel request with the same key committed first; our write was rolled back with it.
            return $this->replay($request, $key, $route, $hash) ?? throw $e;
        }
    }

    private function replay(Request $request, string $key, string $route, string $hash): ?JsonResponse
    {
        $row = DB::connection('tenant')->table('idempotency_keys')
            ->where('user_id', $request->user()->id)->where('key', $key)
            ->where('created_at', '>', now()->subHours(self::HOURS))->first();

        if (! $row) {
            return null;
        }
        if ($row->request_hash !== $hash || $row->route !== $route) {
            return ApiResponse::error('idempotency_key_reused', 'This Idempotency-Key was already used for a different request.', 409);
        }

        return response()->json(json_decode($row->response_body, true), $row->response_status)->header('Idempotent-Replayed', 'true');
    }

    /** Sorted keys at every level, so key order in the JSON body does not change the hash. */
    public static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map([self::class, 'canonical'], $value);
    }
}
