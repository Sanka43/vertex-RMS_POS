<?php

namespace App\Core\Console;

use App\Core\Backup\BackupFailed;
use App\Core\Backup\BackupRetention;
use Illuminate\Console\Command;

class BackupPrune extends Command
{
    protected $signature = 'rms:backup:prune {--dry-run : only list the files}';

    protected $description = 'Remove backups past their retention, in both locations';

    public function handle(BackupRetention $retention): int
    {
        if ($this->option('dry-run')) {
            $expired = $retention->expired();
            $expired->each(fn ($r) => $this->line((string) $r->file_name));
            $this->info("{$expired->count()} would be removed.");

            return self::SUCCESS;
        }

        try {
            $this->info("{$retention->prune()} removed.");
        } catch (BackupFailed $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
