<?php

namespace App\Core\Console;

use App\Core\Backup\BackupFailed;
use App\Core\Backup\BackupFiles;
use App\Core\Backup\BackupFolder;
use App\Core\Backup\BackupService;
use App\Core\Backup\Keys;
use App\Core\Backup\RestoreService;
use App\Core\Tenant\Tenant;
use Illuminate\Console\Command;

class BackupDrill extends Command
{
    protected $signature = 'rms:backup:drill {slug? : one tenant} {--control : only the control database} {--private-key= : path of the private key file}';

    protected $description = 'Restore the newest backups into temporary rms_drill_* databases, check them, and remove those databases';

    public function handle(RestoreService $restores): int
    {
        $slug = $this->argument('slug');
        if ($slug && $this->option('control')) {
            $this->error('Use either a tenant or --control.');

            return self::INVALID;
        }

        try {
            $key = Keys::readPrivate($this->option('private-key'));
            $files = BackupFiles::in(BackupFolder::main());
        } catch (BackupFailed $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $targets = match (true) {
            (bool) $slug => [Tenant::query()->where('slug', $slug)->firstOrFail()],
            (bool) $this->option('control') => [null],
            default => [...BackupService::tenants()->all(), null],
        };
        $failed = 0;

        foreach ($targets as $tenant) {
            $label = $tenant->slug ?? 'control';
            $started = microtime(true);
            $file = collect($files[$tenant->id ?? 'control'] ?? [])->firstWhere('recorded', true);
            try {
                $restores->drill($tenant, $file['path'] ?? throw new BackupFailed('No recorded backup file was found.'), $key);
                $this->info(sprintf('%s: restored and checked in %.1f s (backup of %s)', $label, microtime(true) - $started, $file['taken_at']));
            } catch (BackupFailed $e) {
                $failed++;
                $this->error("{$label}: {$e->getMessage()}");
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
