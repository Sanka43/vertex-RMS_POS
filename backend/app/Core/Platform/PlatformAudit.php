<?php

namespace App\Core\Platform;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** One platform_audit_logs row per mutating platform call (docs/m8-spec.md, platform side). */
class PlatformAudit
{
    public static function record(?PlatformUser $user, string $action, string $entityType, ?string $entityId, array $metadata = []): void
    {
        DB::connection('control')->table('platform_audit_logs')->insert([
            'id' => (string) Str::uuid7(),
            'user_id' => $user?->id,
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'metadata' => json_encode($metadata),
            'created_at' => now(),
        ]);
    }
}
