<?php

namespace App\Modules\Integrations;

use App\Core\Http\RuleViolation;
use App\Core\Tenant\Tenant;
use App\Core\Tenant\TenantManager;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

/** One webhook try. Carries the tenant id; re-queues itself with backoff until 5 tries. Never logs the secret or the body. */
class DeliverWebhook implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(public string $tenantId, public string $deliveryId) {}

    public function handle(TenantManager $tenants, UrlGuard $guard, Webhooks $webhooks): void
    {
        $tenant = Tenant::query()->find($this->tenantId);
        if ($tenant) {
            $tenants->run($tenant, fn () => $this->attempt($guard, $webhooks));
        }
    }

    /**
     * Guzzle request options: https only (Guzzle's own 'protocols' option; raw CURLOPT_PROTOCOLS is
     * rejected by Guzzle), no redirects, and the connection pinned to the IP that passed the SSRF check.
     *
     * @param  array{host: string, port: int|string, ip: string}  $pin
     * @return array<string, mixed>
     */
    public static function requestOptions(array $pin): array
    {
        return [
            'allow_redirects' => false, 'connect_timeout' => 5, 'timeout' => 10, 'protocols' => ['https'],
            'curl' => [CURLOPT_RESOLVE => ["{$pin['host']}:{$pin['port']}:".(str_contains($pin['ip'], ':') ? "[{$pin['ip']}]" : $pin['ip'])]],
        ];
    }

    private function attempt(UrlGuard $guard, Webhooks $webhooks): void
    {
        $db = DB::connection('tenant');
        $d = $db->table('webhook_deliveries')->where('id', $this->deliveryId)->first();
        if (! $d || $d->status !== 'pending') {
            return;
        }
        $endpoint = $db->table('webhook_endpoints')->where('id', $d->webhook_endpoint_id)->first();
        $attempt = $d->attempts + 1;
        $code = null;
        $error = null;
        if (! $endpoint || ! $endpoint->is_active) {
            $db->table('webhook_deliveries')->where('id', $d->id)->update(['status' => 'failed', 'last_error' => 'Endpoint disabled', 'next_attempt_at' => null, 'updated_at' => now()]);

            return;
        }
        try {
            $pin = $guard->check($endpoint->url);
            $ts = now()->getTimestamp();
            $body = $d->payload;
            $response = Http::withOptions(self::requestOptions($pin))->withHeaders([
                'X-RMS-Event' => $d->event, 'X-RMS-Delivery' => $d->id,
                'X-RMS-Signature' => Webhooks::sign(Crypt::decryptString($endpoint->secret_encrypted), $ts, $body),
                'User-Agent' => 'RMS-Webhooks/1',
            ])->withBody($body, 'application/json')->post($endpoint->url);
            $code = $response->status();
            $ok = $response->successful();
            $error = $ok ? null : "HTTP {$code}";
        } catch (Throwable $e) {
            $ok = false;
            $error = $e instanceof RuleViolation ? $e->getMessage() : class_basename($e);
        }

        $done = $ok || $attempt >= Webhooks::MAX_ATTEMPTS;
        $delay = $done ? 0 : Webhooks::BACKOFF[$attempt - 1];
        $db->table('webhook_deliveries')->where('id', $d->id)->update(['attempts' => $attempt, 'response_code' => $code, 'last_error' => $error,
            'status' => $ok ? 'succeeded' : ($done ? 'failed' : 'pending'), 'delivered_at' => $ok ? now() : null,
            'next_attempt_at' => $done ? null : now()->addSeconds($delay), 'updated_at' => now()]);
        IntegrationLog::record('webhook', $endpoint->id, $d->event.' try '.$attempt, $ok, $error);
        if (! $done) {
            $webhooks->queue($d->id, $delay);
        }
    }
}
