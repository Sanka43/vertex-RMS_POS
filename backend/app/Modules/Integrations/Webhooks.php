<?php

namespace App\Modules\Integrations;

use App\Core\Tenant\TenantManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Outgoing webhooks (docs/m14-spec.md "b. Decisions" 3–4). One delivery row per endpoint and event; the job sends it with
 * `X-RMS-Signature: t=<unix>,v1=<hex HMAC-SHA256 of "<t>.<body>" with the endpoint secret>`, 5 tries with backoff, replayable.
 */
class Webhooks
{
    public const MAX_ATTEMPTS = 5;

    /** Seconds before tries 2–5. */
    public const BACKOFF = [30, 120, 600, 1800];

    public function __construct(private TenantManager $tenants) {}

    public static function newSecret(): string
    {
        return 'whsec_'.Str::random(40);
    }

    public static function sign(string $secret, int $timestamp, string $body): string
    {
        return 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }

    /** Queue the event for every active endpoint subscribed to it (after the surrounding transaction commits). */
    public function emit(string $event, array $data, ?string $onlyEndpoint = null): array
    {
        $db = DB::connection('tenant');
        $endpoints = $db->table('webhook_endpoints')->where('is_active', true)
            ->when($onlyEndpoint, fn ($q) => $q->where('id', $onlyEndpoint), fn ($q) => $q->whereRaw('events @> ?::jsonb', [json_encode([$event])]))
            ->pluck('id');
        $ids = [];
        foreach ($endpoints as $endpointId) {
            $id = (string) Str::uuid7();
            $db->table('webhook_deliveries')->insert(['id' => $id, 'webhook_endpoint_id' => $endpointId, 'event' => $event,
                'payload' => json_encode(['id' => $id, 'event' => $event, 'created_at' => now()->toIso8601String(), 'data' => $data]),
                'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
            $this->queue($id);
            $ids[] = $id;
        }

        return $ids;
    }

    /** A new delivery with the same payload (event id kept so receivers can de-duplicate). */
    public function replay(object $delivery): string
    {
        $id = (string) Str::uuid7();
        DB::connection('tenant')->table('webhook_deliveries')->insert(['id' => $id, 'webhook_endpoint_id' => $delivery->webhook_endpoint_id,
            'event' => $delivery->event, 'payload' => $delivery->payload, 'status' => 'pending', 'replay_of' => $delivery->id,
            'created_at' => now(), 'updated_at' => now()]);
        $this->queue($id);

        return $id;
    }

    public function queue(string $deliveryId, int $delay = 0): void
    {
        $job = DeliverWebhook::dispatch($this->tenants->current()->id, $deliveryId)->afterCommit();
        if ($delay > 0) {
            $job->delay(now()->addSeconds($delay));
        }
    }
}
