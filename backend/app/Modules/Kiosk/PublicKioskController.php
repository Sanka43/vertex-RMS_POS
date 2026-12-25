<?php

namespace App\Modules\Kiosk;

use App\Core\Http\ApiResponse;
use App\Core\Tenant\TenantManager;
use App\Modules\Business\Branch;
use App\Modules\Qr\QrPresenter;
use App\Modules\Qr\QrService;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Kiosk device API (docs/m13-spec.md §c decisions 1–3, 6): X-Tenant + X-Kiosk-Token, no Sanctum. Unknown, disabled or unpaired
 * token → 401 with no detail; repeated 401s from one IP are throttled. Prices only from the server; the kiosk never takes payment.
 */
class PublicKioskController
{
    /** name => [max attempts, decay seconds]; keys carry the tenant id. */
    private const LIMITS = ['menu' => [60, 60], 'quote' => [30, 60], 'order' => [10, 60], '401' => [20, 600]];

    public function __construct(private TenantManager $tenants, private KioskService $service, private QrPresenter $qr) {}

    /** GET /menu: branch name, currency and the `kiosk` channel menu with live availability. */
    public function menu(Request $request): JsonResponse
    {
        [$kiosk, $branch] = $this->resolve($request);
        $this->limit('menu', $kiosk->id);

        return ApiResponse::ok([
            'kiosk' => ['name' => $kiosk->name, 'kiosk_code' => $kiosk->kiosk_code],
            'branch' => ['name' => $branch->name, 'currency' => $branch->currency ?: config('rms.default_currency')],
            'categories' => $this->qr->categories($branch, 'kiosk'),
        ]);
    }

    public function quote(Request $request): JsonResponse
    {
        [$kiosk, $branch] = $this->resolve($request);
        $this->limit('quote', $kiosk->id);

        return ApiResponse::ok($this->service->quote($branch, $kiosk, $this->clean($request->validate($this->rules(false)))));
    }

    public function order(Request $request): JsonResponse
    {
        [$kiosk, $branch] = $this->resolve($request);
        $this->limit('order', $kiosk->id);

        return ApiResponse::ok($this->service->place($branch, $kiosk, $this->clean($request->validate($this->rules(true)))), 'Order placed', 201);
    }

    // ---- helpers ----

    /** @return array{Kiosk, Branch} */
    private function resolve(Request $request): array
    {
        $ip = (string) $request->ip();
        $this->tooMany($this->key('401', $ip), self::LIMITS['401'][0]);
        $kiosk = $this->service->byToken($request->header('X-Kiosk-Token'));
        if (! $kiosk) {
            RateLimiter::hit($this->key('401', $ip), self::LIMITS['401'][1]);
            $this->fail('unauthenticated', 'This kiosk is not paired. Please ask staff.', 401);
        }
        $this->service->touch($kiosk);

        return [$kiosk, Branch::query()->findOrFail($kiosk->branch_id)];
    }

    private function rules(bool $order): array
    {
        return [
            'dining' => ['required', 'in:takeaway,eat_in'],
            'name' => ['nullable', 'string', 'max:80', 'regex:/\pL/u'],
            'lines' => ['required', 'array', 'min:1', 'max:30'],
            'lines.*.menu_item_id' => ['required', 'uuid'],
            'lines.*.variant_id' => ['nullable', 'uuid'],
            'lines.*.modifier_ids' => ['sometimes', 'array', 'max:20'],
            'lines.*.modifier_ids.*' => ['uuid'],
            'lines.*.components' => ['sometimes', 'array', 'max:30'],
            'lines.*.components.*.group_id' => ['required', 'uuid'],
            'lines.*.components.*.item_variant_id' => ['required', 'uuid'],
            'lines.*.qty' => ['required', 'integer', 'between:1,50'],
            'lines.*.note' => ['nullable', 'string', 'max:2000'],
        ] + ($order ? ['idempotency_key' => ['required', 'string', 'min:16', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/']] : []);
    }

    /** Only these keys are read: client prices and totals are ignored. */
    private function clean(array $d): array
    {
        $name = isset($d['name']) ? trim(strip_tags($d['name'])) : '';

        return [
            'dining' => $d['dining'], 'name' => $name === '' ? null : $name, 'idempotency_key' => $d['idempotency_key'] ?? null,
            'lines' => array_map(fn ($l) => ['menu_item_id' => $l['menu_item_id'], 'variant_id' => $l['variant_id'] ?? null,
                'modifier_ids' => $l['modifier_ids'] ?? [], 'components' => $l['components'] ?? null, 'qty' => (int) $l['qty'],
                'note' => QrService::cleanNote($l['note'] ?? null)], $d['lines']),
        ];
    }

    private function limit(string $name, string $suffix): void
    {
        $key = $this->key($name, $suffix);
        $this->tooMany($key, self::LIMITS[$name][0]);
        RateLimiter::hit($key, self::LIMITS[$name][1]);
    }

    private function tooMany(string $key, int $max): void
    {
        if (RateLimiter::tooManyAttempts($key, $max)) {
            Log::warning('kiosk.limiter', ['key' => explode(':', $key)[0], 'ip' => request()->ip()]);
            $wait = max(1, RateLimiter::availableIn($key));
            $this->fail('rate_limited', "Too many tries. Please wait {$wait} seconds.", 429, ['Retry-After' => (string) $wait]);
        }
    }

    private function key(string $name, string $suffix): string
    {
        return 'kiosk-'.$name.':'.$this->tenants->current()?->id.':'.$suffix;
    }

    private function fail(string $code, string $message, int $status, array $headers = []): never
    {
        throw new HttpResponseException(ApiResponse::error($code, $message, $status)->withHeaders($headers));
    }
}
