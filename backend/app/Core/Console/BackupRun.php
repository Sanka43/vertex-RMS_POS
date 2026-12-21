<?php

namespace App\Core\Console;

use App\Core\Backup\BackupFailed;
use App\Core\Backup\BackupFolder;
use App\Core\Backup\BackupRecord;
use App\Core\Backup\BackupService;
use App\Core\Backup\Keys;
use App\Core\Tenant\Tenant;
use Illuminate\Console\Command;

class BackupRun extends Command
{
    protected $signature = 'rms:backup:run {slug? : one tenant} {--control : only the control database} {--kind=manual : scheduled|pre_upgrade|manual}';

    protected $description = 'Back up every tenant and then control, or only one database';

    public function handle(BackupService $backups): int
    {
        $kind = (string) $this->option('kind');
        $slug = $this->argument('slug');
        if (! in_array($kind, BackupRecord::KINDS, true) || ($slug && $this->option('control'))) {
            $this->error('Use --kind=scheduled, pre_upgrade or manual, and either a tenant or --control.');

            return self::INVALID;
        }

        try { // One clear message instead of one failure per database.
            BackupFolder::main();
            Keys::publicKey();
        } catch (BackupFailed $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        // Control goes last, so it holds the records of the tenant files made in the same run.
        $targets = match (true) {
            (bool) $slug => [Tenant::query()->where('slug', $slug)->firstOrFail()],
            (bool) $this->option('control') => [null],
            default => [...BackupService::tenants()->all(), null],
        };
        $problems = 0;

        foreach ($targets as $tenant) {
            $label = $tenant->slug ?? 'control';
            $started = microtime(true);
            try {
                $record = $backups->backup($tenant, $kind);
                $this->info(sprintf('%s: ok, %s, %.1f s, %s', $label, self::size($record->size_bytes), microtime(true) - $started, $record->file_name));
                if ($record->copy_status === 'failed') {
                    $problems++;
                    $this->error("{$label}: the copy to the second location failed.");
                } elseif ($record->copy_status === 'not_configured') {
                    $this->warn("{$label}: no second location is set (RMS_BACKUP_COPY_PATH).");
                }
            } catch (BackupFailed $e) {
                $problems++;
                $this->error("{$label}: {$e->getMessage()}");
            }
        }

        return $problems ? self::FAILURE : self::SUCCESS;
    }

    public static function size(?int $bytes): string
    {
        return $bytes === null ? '-' : number_format($bytes / 1048576, 2).' MB';
    }
}
