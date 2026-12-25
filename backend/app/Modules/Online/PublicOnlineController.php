<?php

namespace App\Modules\Online;

use App\Core\Http\ApiResponse;
use App\Core\Http\RuleViolation;
use App\Core\Tenant\TenantManager;
use App\Modules\Business\Branch;
use App\Modules\Qr\QrService;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Public online store (docs/m13-spec.md §b decision 3): no auth, X-Tenant (or verified domain) plus the branch public slug.
 * Throttled like the QR routes (keys carry the tenant id); prices only from the server.
 */
class PublicOnlineController
{
    /** name => [max attempts, decay seconds]. */
    private const LIMITS = [
        'tenant' => [600, 60], 'browse' => [60, 60], 'quote' => [30, 60], 'order' => [5, 600], 'order-store' => [120, 600],
        'track' => [60, 60], '404' => [20, 600],
    ];

    public function __construct(private TenantManager $tenants, private OnlineService $service, private OnlinePresenter $present) {}

    /** GET /{slug} */
    public function store(Request $request, string $slug): JsonResponse
    {
        [$branch, $s] = $this->resolve($request, $slug);
        $this->limit('browse', $slug.'|'.$request->ip());
        $zones = DeliveryZone::query()->where('branch_id', $branch->id)->where('status', 'active')->orderBy('sort_order')->orderBy('name')->get();

        return ApiResponse::ok($this->present->store($branch, $s, $zones));
    }

    /** POST /{slug}/quote */
    public function quote(Request $request, string $slug): JsonResponse
    {
        [$branch, $s] = $this->resolve($request, $slug);
        $this->limit('quote', $request->ip());
        $data = $this->clean($request->validate($this->rules(false)));

        return ApiResponse::ok($this->service->quote($branch, $s, $data));
    }

    /** POST /{slug}/orders */
    public function order(Request $request, string $slug): JsonResponse
    {
        [$branch, $s] = $this->resolve($request, $slug);
        $this->limit('order', $request->ip(), 'order-store', $branch->id);
        $data = $request->validate($this->rules(true));
        if (($data['website'] ?? '') !== '') {
            Log::info('online.honeypot', ['ip' => $request->ip()]);
            throw new RuleViolation('online_refused', 'We could not take this order. Please call the restaurant.', 422);
        }

        return ApiResponse::ok($this->service->place($branch, $s, $this->clean($data), $request->ip()), 'Order placed', 201);
    }

    /** GET /track/{token}: status and ETA only. */
    public function track(Request $request, string $token): JsonResponse
    {
        $this->limit('tenant', '');
        $ip = (string) $request->ip();
        $this->tooMany($this->key('404', $ip), self::LIMITS['404'][0], '404');
        $this->limit('track', $ip);
        $o = $this->service->byToken($token);
        if (! $o) {
            RateLimiter::hit($this->key('404', $ip), self::LIMITS['404'][1]);
            $this->fail('online_order_not_found', 'We could not find this order.', 404);
        }

        return ApiResponse::ok($this->present->tracking($o->load('order'), Branch::query()->findOrFail($o->branch_id)));
    }

    // ---- helpers ----

    /** @return array{Branch, OnlineSettings} Unknown slug, disabled store and inactive branch look the same (404). */
    private function resolve(Request $request, string $slug): array
    {
        $this->limit('tenant', '');
        $ip = (string) $request->ip();
        $this->tooMany($this->key('404', $ip), self::LIMITS['404'][0], '404');
        $s = strlen($slug) <= 60 ? OnlineSettings::query()->where('public_slug', strtolower($slug))->first() : null;
        $branch = $s ? Branch::query()->find($s->branch_id) : null;
        if (! $s || ! $s->enabled || ! $branch || in_array($branch->status, ['archived', 'inactive'], true)) {
            RateLimiter::hit($this->key('404', $ip), self::LIMITS['404'][1]);
            $this->fail('online_store_not_found', 'This online store does not exist.', 404);
        }

        return [$branch, $s];
    }

    private function rules(bool $order): array
    {
        return [
            'fulfilment' => ['required', 'in:pickup,delivery'],
            'zone_id' => ['required_if:fulfilment,delivery', 'prohibited_if:fulfilment,pickup', 'nullable', 'uuid'],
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
        ] + ($order ? [
            'idempotency_key' => ['required', 'string', 'min:16', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'],
            'name' => ['required', 'string', 'max:80', 'regex:/\pL/u'],
            'phone' => ['required', 'string', 'max:20'],
            'address' => ['required_if:fulfilment,delivery', 'prohibited_if:fulfilment,pickup', 'nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'website' => ['nullable', 'string', 'max:200'], // honeypot (decision 4)
        ] : []);
    }

    /** Only these keys are read: client prices, totals, tax and fees are ignored. */
    private function clean(array $d): array
    {
        return [
            'fulfilment' => $d['fulfilment'], 'zone_id' => $d['zone_id'] ?? null,
            'name' => strip_tags($d['name'] ?? 'Guest'), 'phone' => $d['phone'] ?? null,
            'address' => isset($d['address']) ? strip_tags($d['address']) : null, 'notes' => $d['notes'] ?? null,
            'idempotency_key' => $d['idempotency_key'] ?? null,
            'lines' => array_map(fn ($l) => ['menu_item_id' => $l['menu_item_id'], 'variant_id' => $l['variant_id'] ?? null,
                'modifier_ids' => $l['modifier_ids'] ?? [], 'components' => $l['components'] ?? null, 'qty' => (int) $l['qty'],
                'note' => QrService::cleanNote($l['note'] ?? null)], $d['lines']),
        ];
    }

    /** Check every given limiter, then count the request on each (pairs of name, key suffix). */
    private function limit(string ...$pairs): void
    {
        $keys = [];
        for ($i = 0; $i < count($pairs); $i += 2) {
            $keys[$pairs[$i]] = $this->key($pairs[$i], $pairs[$i + 1]);
            $this->tooMany($keys[$pairs[$i]], self::LIMITS[$pairs[$i]][0], $pairs[$i]);
        }
        foreach ($keys as $name => $key) {
            RateLimiter::hit($key, self::LIMITS[$name][1]);
        }
    }

    private function tooMany(string $key, int $max, string $name): void
    {
        if (RateLimiter::tooManyAttempts($key, $max)) {
            Log::warning('online.limiter', ['limiter' => "online-{$name}", 'ip' => request()->ip()]);
            $wait = max(1, RateLimiter::availableIn($key));
            $this->fail('rate_limited', "Too many tries. Please wait {$wait} seconds.", 429, ['Retry-After' => (string) $wait]);
        }
    }

    private function key(string $name, string $suffix): string
    {
        return 'online-'.$name.':'.$this->tenants->current()?->id.':'.$suffix;
    }

    private function fail(string $code, string $message, int $status, array $headers = []): never
    {
        throw new HttpResponseException(ApiResponse::error($code, $message, $status)->withHeaders($headers));
    }
}
