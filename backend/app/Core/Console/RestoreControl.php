<?php

namespace App\Core\Console;

use App\Core\Backup\BackupFailed;
use App\Core\Backup\Keys;
use App\Core\Backup\RestoreService;
use Illuminate\Console\Command;

class RestoreControl extends Command
{
    protected $signature = 'rms:restore:control {file}
        {--database= : existing empty database on the configured server}
        {--private-key= : path of the private key file}
        {--sha256= : expected hash of the file}';

    protected $description = 'Restore the control database into an empty database. Refuses one that has tables';

    public function handle(RestoreService $restores): int
    {
        $database = (string) $this->option('database');
        if ($database === '') {
            $this->error('Pass --database=<existing empty database>.');

            return self::INVALID;
        }
        $restores->onStep = fn (string $step) => $this->line("  {$step}");
        $started = microtime(true);

        try {
            $result = $restores->control($this->argument('file'), $database, Keys::readPrivate($this->option('private-key')), $this->option('sha256'));
        } catch (BackupFailed $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf('Control is restored into %s (%.1f s), with %d tenants.', $database, microtime(true) - $started, $result['tenants']));
        if ($result['unreadable']) {
            $this->error("{$result['unreadable']} tenants have credentials that this APP_KEY cannot open.");

            return self::FAILURE;
        }
        $this->warn('Every tenant still points at its old database server. Set DB_DATABASE, then run rms:restore:tenants with --db-host and --db-port BEFORE starting the application.');

        return self::SUCCESS;
    }
}
