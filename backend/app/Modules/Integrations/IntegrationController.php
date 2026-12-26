<?php

namespace App\Modules\Integrations;

use App\Core\Audit\Audit;
use App\Core\Authorization\Access;
use App\Core\Http\ApiResponse;
use App\Core\Http\RuleViolation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Webhooks, API keys, integration log and health (docs/m14-spec.md "b. API"). Tenant-wide settings: every action needs a
 * tenant-wide grant of its permission (a branch- or business-scoped grant is refused with 403).
 */
class IntegrationController
{
    public function __construct(private Access $access, private Webhooks $webhooks) {}

    private function gate(Request $request, string $permission): void
    {
        $this->access->authorize($request->user(), $permission);
    }

    // ---- webhooks ----

    public function webhooks(Request $request): JsonResponse
    {
        $this->gate($request, 'integrations.manage');

        return ApiResponse::ok(['events' => Events::WEBHOOKS, 'endpoints' => WebhookEndpoint::query()->orderBy('name')->get()
            ->map(fn ($e) => $this->endpoint($e))->all()]);
    }

    public function storeWebhook(Request $request): JsonResponse
    {
        $this->gate($request, 'integrations.manage');
        $d = $this->validateEndpoint($request, true);
        app(UrlGuard::class)->check($d['url']);
        $secret = Webhooks::newSecret();
        $e = DB::connection('tenant')->transaction(function () use ($d, $secret, $request) {
            $e = WebhookEndpoint::create($d + ['secret_encrypted' => Crypt::encryptString($secret), 'is_active' => $d['is_active'] ?? true, 'created_by' => $request->user()->id]);
            Audit::record('webhook.created', $e, null, $e->only(['name', 'url', 'events', 'is_active']));

            return $e;
        });

        return ApiResponse::ok($this->endpoint($e) + ['secret' => $secret], 'Webhook added. Copy the signing secret now: it is shown only once.', 201);
    }

    public function updateWebhook(Request $request, string $endpoint): JsonResponse
    {
        $this->gate($request, 'integrations.manage');
        $e = WebhookEndpoint::query()->findOrFail($endpoint);
        $d = $this->validateEndpoint($request, false);
        if (isset($d['url'])) {
            app(UrlGuard::class)->check($d['url']);
        }
        DB::connection('tenant')->transaction(function () use ($e, $d) {
            $old = $e->only(['name', 'url', 'events', 'is_active']);
            $e->update($d);
            Audit::record('webhook.updated', $e, $old, $e->only(['name', 'url', 'events', 'is_active']));
        });

        return ApiResponse::ok($this->endpoint($e->fresh()));
    }

    public function destroyWebhook(Request $request, string $endpoint): JsonResponse
    {
        $this->gate($request, 'integrations.manage');
        $e = WebhookEndpoint::query()->findOrFail($endpoint);
        DB::connection('tenant')->transaction(function () use ($e) {
            Audit::record('webhook.deleted', $e, $e->only(['name', 'url']));
            $e->delete();
        });

        return ApiResponse::ok(null, 'Webhook removed.');
    }

    public function rotateWebhook(Request $request, string $endpoint): JsonResponse
    {
        $this->gate($request, 'integrations.manage');
        $e = WebhookEndpoint::query()->findOrFail($endpoint);
        $secret = Webhooks::newSecret();
        DB::connection('tenant')->transaction(function () use ($e, $secret) {
            $e->update(['secret_encrypted' => Crypt::encryptString($secret)]);
            Audit::record('webhook.secret_rotated', $e);
        });

        return ApiResponse::ok($this->endpoint($e) + ['secret' => $secret], 'New signing secret. Copy it now: it is shown only once.');
    }

    public function testWebhook(Request $request, string $endpoint): JsonResponse
    {
        $this->gate($request, 'integrations.manage');
        $e = WebhookEndpoint::query()->findOrFail($endpoint);
        if (! $e->is_active) {
            throw new RuleViolation('webhook_disabled', 'Turn the webhook on before testing it.', 409);
        }
        [$id] = $this->webhooks->emit('ping', ['message' => 'Test from RMS'], $e->id);

        return ApiResponse::ok($this->delivery(DB::connection('tenant')->table('webhook_deliveries')->find($id)), 'Test sent.', 202);
    }

    public function deliveries(Request $request, string $endpoint): JsonResponse
    {
        $this->gate($request, 'integrations.view');
        WebhookEndpoint::query()->findOrFail($endpoint);
        $d = $request->validate(['status' => ['nullable', 'in:pending,succeeded,failed']]);
        $page = DB::connection('tenant')->table('webhook_deliveries')->where('webhook_endpoint_id', $endpoint)
            ->when($d['status'] ?? null, fn ($q, $s) => $q->where('status', $s))->orderByDesc('created_at')->orderByDesc('id')->paginate(50);

        return ApiResponse::ok(array_map(fn ($r) => $this->delivery($r), $page->items()), 'OK', 200, ['page' => $page->currentPage(), 'total' => $page->total()]);
    }

    public function replay(Request $request, string $endpoint, string $delivery): JsonResponse
    {
        $this->gate($request, 'integrations.manage');
        $e = WebhookEndpoint::query()->findOrFail($endpoint);
        $d = DB::connection('tenant')->table('webhook_deliveries')->where('webhook_endpoint_id', $endpoint)->where('id', $delivery)->first()
            ?? throw new RuleViolation('not_found', 'Delivery not found.', 404);
        if ($d->status === 'pending') {
            throw new RuleViolation('delivery_pending', 'This delivery is still being tried.', 409);
        }
        if (! $e->is_active) {
            throw new RuleViolation('webhook_disabled', 'Turn the webhook on before replaying.', 409);
        }
        $id = $this->webhooks->replay($d);
        Audit::record('webhook.replayed', $e, null, ['delivery_id' => $d->id, 'new_delivery_id' => $id]);

        return ApiResponse::ok($this->delivery(DB::connection('tenant')->table('webhook_deliveries')->find($id)), 'Replay sent.', 202);
    }

    // ---- API keys ----

    public function keys(Request $request): JsonResponse
    {
        $this->gate($request, 'apikeys.manage');

        return ApiResponse::ok(['scopes' => ApiKeys::SCOPES, 'keys' => DB::connection('tenant')->table('api_keys')->orderByDesc('created_at')->get()
            ->map(fn ($k) => ApiKeys::present($k))->all()]);
    }

    public function storeKey(Request $request): JsonResponse
    {
        $this->gate($request, 'apikeys.manage');
        $d = $request->validate(['name' => ['required', 'string', 'max:80', 'regex:/\S/'], 'scopes' => ['required', 'array', 'min:1'], 'scopes.*' => ['in:'.implode(',', ApiKeys::SCOPES)]]);
        [$key, $row] = $this->issue(trim($d['name']), array_values(array_unique($d['scopes'])), $request->user()->id);

        return ApiResponse::ok(ApiKeys::present($row) + ['key' => $key], 'API key created. Copy it now: it is shown only once.', 201);
    }

    /** Rotate = revoke the old key and issue a new one with the same name and scopes. */
    public function rotateKey(Request $request, string $key): JsonResponse
    {
        $this->gate($request, 'apikeys.manage');
        $old = ApiKey::query()->where('status', 'active')->findOrFail($key);
        [$full, $row] = DB::connection('tenant')->transaction(function () use ($old, $request) {
            $old->update(['status' => 'revoked', 'revoked_at' => now()]);
            Audit::record('api_key.revoked', $old, null, ['prefix' => $old->prefix, 'reason' => 'rotated']);

            return $this->issue($old->name, $old->scopes, $request->user()->id);
        });

        return ApiResponse::ok(ApiKeys::present($row) + ['key' => $full], 'New key issued; the old one no longer works. Copy it now: it is shown only once.', 201);
    }

    public function revokeKey(Request $request, string $key): JsonResponse
    {
        $this->gate($request, 'apikeys.manage');
        $k = ApiKey::query()->findOrFail($key);
        if ($k->status === 'active') {
            DB::connection('tenant')->transaction(function () use ($k) {
                $k->update(['status' => 'revoked', 'revoked_at' => now()]);
                Audit::record('api_key.revoked', $k, null, ['prefix' => $k->prefix]);
            });
        }

        return ApiResponse::ok(ApiKeys::present(DB::connection('tenant')->table('api_keys')->find($k->id)), 'Key revoked.');
    }

    // ---- log and health ----

    public function logs(Request $request): JsonResponse
    {
        $this->gate($request, 'integrations.view');
        $d = $request->validate(['integration' => ['nullable', 'in:webhook,email,sms,public_api'], 'ok' => ['nullable', 'boolean'], 'target' => ['nullable', 'string', 'max:120']]);
        $page = DB::connection('tenant')->table('integration_logs')
            ->when($d['integration'] ?? null, fn ($q, $v) => $q->where('integration', $v))
            ->when(isset($d['ok']), fn ($q) => $q->where('ok', (bool) $d['ok']))
            ->when($d['target'] ?? null, fn ($q, $v) => $q->where('target', $v))
            ->orderByDesc('created_at')->orderByDesc('id')->paginate(50);

        return ApiResponse::ok(array_map(fn ($r) => ['id' => $r->id, 'integration' => $r->integration, 'target' => $r->target, 'action' => $r->action,
            'ok' => (bool) $r->ok, 'detail' => $r->detail, 'created_at' => $r->created_at], $page->items()), 'OK', 200, ['page' => $page->currentPage(), 'total' => $page->total()]);
    }

    public function health(Request $request): JsonResponse
    {
        $this->gate($request, 'integrations.view');
        $db = DB::connection('tenant');
        $names = $db->table('webhook_endpoints')->pluck('name', 'id');
        $since = now()->subDay();
        $fails = $db->table('integration_logs')->where('created_at', '>=', $since)->where('ok', false)
            ->groupBy('integration', 'target')->selectRaw('integration, target, count(*) AS n')->get()->keyBy(fn ($r) => "{$r->integration}|{$r->target}");
        $rows = $db->table('integration_health')->orderBy('integration')->orderBy('target')->get()->map(fn ($h) => [
            'integration' => $h->integration, 'target' => $h->target, 'name' => $h->integration === 'webhook' ? ($names[$h->target] ?? null) : null,
            'status' => $h->consecutive_failures >= IntegrationLog::ALERT_AFTER ? 'failing' : ($h->consecutive_failures > 0 ? 'degraded' : 'ok'),
            'last_success_at' => $h->last_success_at, 'last_failure_at' => $h->last_failure_at, 'consecutive_failures' => (int) $h->consecutive_failures,
            'failures_24h' => (int) ($fails["{$h->integration}|{$h->target}"]->n ?? 0), 'alerted_at' => $h->alerted_at,
        ])->all();

        return ApiResponse::ok(['integrations' => $rows, 'sms_driver' => config('rms.sms_driver', 'log'), 'mail_driver' => config('mail.default')]);
    }

    // ---- helpers ----

    /** @return array{string, object} */
    private function issue(string $name, array $scopes, string $userId): array
    {
        [$prefix, $key] = ApiKeys::generate();
        $k = DB::connection('tenant')->transaction(function () use ($name, $scopes, $userId, $prefix, $key) {
            $k = ApiKey::create(['name' => $name, 'prefix' => $prefix, 'key_hash' => ApiKeys::hash($key), 'scopes' => $scopes, 'status' => 'active', 'created_by' => $userId]);
            Audit::record('api_key.created', $k, null, ['name' => $name, 'prefix' => $prefix, 'scopes' => $scopes]);

            return $k;
        });

        return [$key, DB::connection('tenant')->table('api_keys')->find($k->id)];
    }

    private function validateEndpoint(Request $request, bool $create): array
    {
        $r = $create ? 'required' : 'sometimes';
        $d = $request->validate([
            'name' => [$r, 'string', 'max:80', 'regex:/\S/'], 'url' => [$r, 'string', 'max:500'],
            'events' => [$r, 'array', 'min:1'], 'events.*' => ['in:'.implode(',', array_diff(Events::WEBHOOKS, ['ping']))], 'is_active' => ['sometimes', 'boolean'],
        ]);
        if (isset($d['url']) && ! UrlGuard::validShape($d['url'])) {
            throw new RuleViolation('unsafe_url', 'Webhook URLs must start with https:// and hold no user name or password.', 422);
        }
        if (isset($d['events'])) {
            $d['events'] = array_values(array_unique($d['events']));
        }
        if (isset($d['name'])) {
            $d['name'] = trim($d['name']);
        }

        return $d;
    }

    private function endpoint(WebhookEndpoint $e): array
    {
        $h = DB::connection('tenant')->table('integration_health')->where('integration', 'webhook')->where('target', $e->id)->first();

        return ['id' => $e->id, 'name' => $e->name, 'url' => $e->url, 'events' => $e->events, 'is_active' => $e->is_active,
            'consecutive_failures' => (int) ($h->consecutive_failures ?? 0), 'last_success_at' => $h->last_success_at ?? null, 'created_at' => $e->created_at];
    }

    private function delivery(object $d): array
    {
        return ['id' => $d->id, 'event' => $d->event, 'status' => $d->status, 'attempts' => (int) $d->attempts, 'response_code' => $d->response_code,
            'last_error' => $d->last_error, 'next_attempt_at' => $d->next_attempt_at, 'delivered_at' => $d->delivered_at, 'replay_of' => $d->replay_of,
            'payload' => json_decode($d->payload, true), 'created_at' => $d->created_at];
    }
}
