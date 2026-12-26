<?php

namespace App\Modules\Integrations;

use App\Core\Tenant\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Public API keys (docs/m14-spec.md "b. Decisions" 5–6). Key = `rms_<prefix>_<secret>`; only an APP_KEY HMAC is stored, the key is
 * shown once. Read-only scopes. Limits: 60 requests a minute per key; per day 1,000 (Starter) or 10,000 (other plans, "Pro").
 */
class ApiKeys
{
    public const SCOPES = ['orders.read', 'menu.read', 'sales.read'];

    public const PER_MINUTE = 60;

    public const PER_DAY = ['starter' => 1000, 'default' => 10000];

    public static function hash(string $key): string
    {
        return hash_hmac('sha256', 'apikey|'.$key, (string) config('app.key'));
    }

    /** @return array{0: string, 1: string} [prefix, full key] */
    public static function generate(): array
    {
        $prefix = Str::lower(Str::random(8));

        return [$prefix, 'rms_'.$prefix.'_'.Str::random(40)];
    }

    public static function find(?string $key): ?object
    {
        if (! is_string($key) || ! preg_match('/^rms_[a-z0-9]{8}_[A-Za-z0-9]{40}$/', $key)) {
            return null;
        }
        $row = DB::connection('tenant')->table('api_keys')->where('key_hash', self::hash($key))->first();

        return $row && $row->status === 'active' ? $row : null;
    }

    public static function dailyLimit(Tenant $tenant): int
    {
        $plan = DB::connection('control')->table('tenant_subscriptions as s')->join('subscription_plans as p', 'p.id', '=', 's.plan_id')
            ->where('s.tenant_id', $tenant->id)->whereIn('s.status', ['active', 'trialing'])->orderByDesc('s.start_date')->value('p.code');

        return self::PER_DAY[$plan] ?? self::PER_DAY['default'];
    }

    /** Shape returned to admins: never the hash. */
    public static function present(object $k): array
    {
        return ['id' => $k->id, 'name' => $k->name, 'prefix' => $k->prefix, 'scopes' => json_decode($k->scopes, true), 'status' => $k->status,
            'last_used_at' => $k->last_used_at, 'revoked_at' => $k->revoked_at, 'created_at' => $k->created_at];
    }
}
