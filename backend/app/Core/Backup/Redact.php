<?php

namespace App\Core\Backup;

use Throwable;

/** Cleans raw tool and database errors before they are logged. */
class Redact
{
    /** Drops the lines that can quote table rows (customer details), then any known password. */
    public static function toolOutput(string $output, array $connection = []): string
    {
        $lines = array_filter(preg_split('/\R/', $output), fn ($l) => trim($l) !== ''
            && ! preg_match('/^\s*(?:pg_restore: |pg_dump: )?(?:detail|context|command was|copy |hint)/i', $l));

        return self::secrets(mb_substr(mb_scrub(implode("\n", $lines)), 0, 4000), [(string) ($connection['password'] ?? '')]);
    }

    /** @param list<string> $more */
    public static function secrets(string $text, array $more = []): string
    {
        $secrets = array_filter([...$more, (string) config('database.connections.control.password'), (string) config('app.key')], fn ($s) => strlen($s) >= 4);

        return $secrets ? str_replace($secrets, '[redacted]', $text) : $text;
    }

    /** Log the cause without its SQL bindings or row values. */
    public static function log(string $what, string $step, Throwable $e): void
    {
        $cause = $e instanceof BackupFailed ? ($e->getPrevious() ?? $e) : $e;
        $message = $cause instanceof \PDOException && $cause->getPrevious() ? $cause->getPrevious()->getMessage() : $cause->getMessage();
        logger()->error($what, ['step' => $step, 'exception' => $cause::class, 'message' => self::toolOutput($message)]);
    }
}
