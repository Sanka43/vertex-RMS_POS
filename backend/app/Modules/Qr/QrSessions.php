<?php

namespace App\Modules\Qr;

use Illuminate\Support\Facades\DB;

/** Secrets and session closing shared by POS (table release) and the QR controllers. */
class QrSessions
{
    public const COOKIE = 'rms_qr';

    /** base64url of 32 random bytes (43 chars). */
    public static function secret(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    public static function hash(string $secret): string
    {
        return hash('sha256', $secret);
    }

    /** The secret part of a presented token: a dev `slug.` prefix is ignored. Null when malformed. */
    public static function tokenSecret(string $presented): ?string
    {
        $secret = str_contains($presented, '.') ? substr($presented, strrpos($presented, '.') + 1) : $presented;

        return preg_match('/^[A-Za-z0-9_-]{43}$/', $secret) ? $secret : null;
    }

    /** §4: bill paid, cancel, transfer, merge, staff close and token rotate/deactivate end the table's sessions. */
    public static function closeForTable(string $tableId, string $reason, ?string $tokenId = null): int
    {
        return DB::connection('tenant')->table('qr_sessions')->where('table_id', $tableId)->whereNull('closed_at')
            ->when($tokenId, fn ($q) => $q->where('qr_token_id', $tokenId))
            ->update(['closed_at' => now(), 'close_reason' => $reason, 'updated_at' => now()]);
    }
}
