<?php

namespace App\Modules\Integrations;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Integration log + health (docs/m14-spec.md "b. Decisions" 7): one row per outbound call or public API refusal; health keeps the
 * last success/failure and the consecutive-failure count per integration+target. The 3rd consecutive failure alerts Owners once
 * (again only after a success). Details never hold secrets, keys or payload bodies.
 */
class IntegrationLog
{
    public const ALERT_AFTER = 3;

    public static function record(string $integration, string $target, string $action, bool $ok, ?string $detail = null): void
    {
        $db = DB::connection('tenant');
        $target = mb_substr($target, 0, 120);
        $db->table('integration_logs')->insert(['id' => (string) Str::uuid7(), 'integration' => $integration, 'target' => $target,
            'action' => mb_substr($action, 0, 60), 'ok' => $ok, 'detail' => $detail === null ? null : mb_substr($detail, 0, 300), 'created_at' => now()]);

        $alert = $db->transaction(function () use ($db, $integration, $target, $ok) {
            $key = ['integration' => $integration, 'target' => $target];
            $db->table('integration_health')->insertOrIgnore($key + ['created_at' => now(), 'updated_at' => now()]);
            $row = $db->table('integration_health')->where($key)->lockForUpdate()->first();
            if ($ok) {
                $db->table('integration_health')->where($key)->update(['last_success_at' => now(), 'consecutive_failures' => 0, 'alerted_at' => null, 'updated_at' => now()]);

                return false;
            }
            $count = $row->consecutive_failures + 1;
            $alert = $count >= self::ALERT_AFTER && $row->alerted_at === null;
            $db->table('integration_health')->where($key)->update(['last_failure_at' => now(), 'consecutive_failures' => $count,
                'alerted_at' => $alert ? now() : $row->alerted_at, 'updated_at' => now()]);

            return $alert;
        });

        // An alert about the alert channel itself (email/sms) would loop; in-app still reaches the Owner.
        if ($alert) {
            app(Notifier::class)->toOwners('integration_failure', 'Integration failing: '.$integration,
                "{$integration} to {$target} failed ".self::ALERT_AFTER.' times in a row.', ['integration' => $integration, 'target' => $target],
                in_array($integration, ['email', 'sms'], true));
        }
    }
}
