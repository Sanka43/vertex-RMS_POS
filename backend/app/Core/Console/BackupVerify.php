<?php

namespace App\Core\Console;

use App\Core\Backup\BackupFailed;
use App\Core\Backup\BackupRecord;
use App\Core\Backup\Keys;
use App\Core\Backup\RestoreService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class BackupVerify extends Command
{
    protected $signature = 'rms:backup:verify {file} {--private-key= : path of the private key file}';

    protected $description = 'Check that a backup file is complete, unchanged and readable. Writes nothing';

    public function handle(RestoreService $restores): int
    {
        try {
            $backup = $restores->verify($this->argument('file'), Keys::readPrivate($this->option('private-key')));
        } catch (BackupFailed $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $header = $backup->header;
        $recorded = rescue(fn () => Str::isUuid($header['backup_id']) ? BackupRecord::query()->find($header['backup_id'])?->sha256 : null, null, false);
        $this->table([], [
            ['Database', $header['tenant_id'] ? "tenant {$header['tenant_id']}" : 'control'],
            ['Taken at', $header['taken_at']],
            ['Backup id', $header['backup_id']],
            ['Schema version', $header['schema_version']],
            ['Same APP_KEY as here', $header['app_key_id'] === Keys::appKeyId() ? 'yes' : 'NO'],
            ['Tables / rows', count($backup->facts['counts']).' / '.array_sum($backup->facts['counts'])],
            ...array_map(fn ($name, $sum) => ["Sum of {$name}", $sum], array_keys($backup->facts['sums']), $backup->facts['sums']),
            ['SHA-256', $backup->sha256],
            ['In the backup records', $recorded === null ? 'no' : ($recorded === $backup->sha256 ? 'yes, same file' : 'YES, BUT DIFFERENT')],
        ]);

        if ($recorded !== null && $recorded !== $backup->sha256) {
            $this->error('This file is not the one that was recorded. Do not use it.');

            return self::FAILURE;
        }
        $this->info('The backup is complete and readable.');

        return self::SUCCESS;
    }
}
