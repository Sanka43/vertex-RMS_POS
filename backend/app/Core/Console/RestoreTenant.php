<?php

namespace App\Core\Console;

use App\Core\Backup\BackupFailed;
use App\Core\Backup\Keys;
use App\Core\Backup\RestoreService;
use App\Core\Tenant\Tenant;
use Illuminate\Console\Command;

class RestoreTenant extends Command
{
    protected $signature = 'rms:restore:tenant {slug} {file}
        {--private-key= : path of the private key file}
        {--sha256= : expected hash, needed when the backup is not in the records}
        {--skip-safety-backup : only when the current database cannot be read}';

    protected $description = 'Restore one suspended tenant into a new database and switch it over. The old database is kept';

    public function handle(RestoreService $restores): int
    {
        $tenant = Tenant::query()->where('slug', $this->argument('slug'))->firstOrFail();
        $restores->onStep = fn (string $step) => $this->line("  {$step}");
        $started = microtime(true);

        try {
            $record = $restores->tenant($tenant, $this->argument('file'), Keys::readPrivate($this->option('private-key')),
                $this->option('sha256'), (bool) $this->option('skip-safety-backup'));
        } catch (BackupFailed $e) {
            $this->error("{$e->getMessage()} {$tenant->slug} still uses its current database.");

            return self::FAILURE;
        }

        $this->info(sprintf('%s is restored (%.1f s) and still suspended. Restore id: %s', $tenant->slug, microtime(true) - $started, $record->id));
        $this->line("New database: {$record->checks['new_database']}");
        $this->line("Old database, kept: {$record->checks['old_database']}");
        if ($record->checks['anonymised_again'] === 'not_checked') {
            $this->warn('The old database could not be read: customers anonymised after this backup must be anonymised again by hand.');
        } else {
            $this->line("Customers anonymised again: {$record->checks['anonymised_again']}");
        }
        $this->line("Check it, then run: rms:tenant:status {$tenant->slug} active");

        return self::SUCCESS;
    }
}
