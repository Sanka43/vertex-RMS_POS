<?php

namespace App\Core\Console;

use App\Core\Backup\BackupFailed;
use App\Core\Backup\BackupFiles;
use App\Core\Backup\BackupService;
use App\Core\Backup\Keys;
use App\Core\Backup\RestoreRecord;
use App\Core\Backup\RestoreService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** New-server recovery. Safe to run again: tenants whose database is already there are left alone. */
class RestoreTenants extends Command
{
    protected $signature = 'rms:restore:tenants
        {--from= : folder with the backup files}
        {--private-key= : path of the private key file}
        {--db-host= : this server, the same as DB_HOST}
        {--db-port= : this server, the same as DB_PORT}
        {--accept-unrecorded : also use files that are newer than the control backup}';

    protected $description = 'On a new server: recreate every tenant role and database from the newest good backup files';

    public function handle(RestoreService $restores): int
    {
        try {
            $key = Keys::readPrivate($this->option('private-key'));
            $files = BackupFiles::in((string) $this->option('from'));
            if ($this->option('db-host') || $this->option('db-port')) {
                $server = config('database.connections.control');
                $moved = $restores->movePointers($this->option('db-host') ?: $server['host'], (int) ($this->option('db-port') ?: $server['port']));
                $this->line("Tenants moved to this server: {$moved}");
            }
        } catch (BackupFailed $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $failed = 0;

        foreach (BackupService::tenants() as $tenant) {
            $pointer = $tenant->database()->firstOrFail();
            if (DB::connection('provisioner')->selectOne('SELECT 1 FROM pg_database WHERE datname = ?', [$pointer->database_name])) {
                // Ours from an earlier run, or something this command must not touch.
                $ours = RestoreRecord::query()->where('tenant_id', $tenant->id)->where('kind', 'restore')->where('status', 'succeeded')
                    ->where('checks->new_database', $pointer->database_name)->exists();
                $ours ? $this->line("{$tenant->slug}: already restored") : $this->error("{$tenant->slug}: its database already exists and was not restored by this command. Left alone.");
                $failed += $ours ? 0 : 1;

                continue;
            }
            $failed += $this->restoreNewest($restores, $tenant, $files[$tenant->id] ?? [], $key) ? 0 : 1;
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function restoreNewest(RestoreService $restores, $tenant, array $files, string $key): bool
    {
        $accept = (bool) $this->option('accept-unrecorded');
        if ($files && ! $accept && ! $files[0]['recorded']) {
            $this->warn("{$tenant->slug}: a newer file is not in the control backup's records and is not used (--accept-unrecorded).");
        }

        // Damaged files are skipped; the next newest is tried.
        foreach ($files as $file) {
            if (! $file['recorded'] && ! $accept) {
                continue;
            }
            $started = microtime(true);
            try {
                $restores->tenantOnNewServer($tenant, $file['path'], $key, $file['recorded'] ? null : hash_file('sha256', $file['path']));
                $this->info(sprintf('%s: restored in %.1f s (backup of %s)', $tenant->slug, microtime(true) - $started, $file['taken_at']));

                return true;
            } catch (BackupFailed $e) {
                $this->error("{$tenant->slug}: backup of {$file['taken_at']}: {$e->getMessage()}");
            }
        }
        $this->error("{$tenant->slug}: NOT restored, no usable backup file.");

        return false;
    }
}
