<?php

namespace App\Core\Console;

use App\Core\Backup\BackupHealth;
use Illuminate\Console\Command;

class BackupStatus extends Command
{
    protected $signature = 'rms:backup:status {--json}';

    protected $description = 'Age, size and copy state of the newest backups. Exit code 1 if any is late, failed or not copied';

    public function handle(BackupHealth $health): int
    {
        $report = $health->report();

        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        } else {
            $this->table(['Database', 'State', 'Age (min)', 'Size', 'Second copy'], array_map(fn ($d) => [
                $d['slug'] ?? 'control', $d['state'], $d['age_minutes'] ?? '-', BackupRun::size($d['size_bytes']), $d['copy_status'] ?? '-',
            ], $report['databases']));
            $drill = $report['last_drill'];
            $this->line('Last restore drill: '.($drill ? "{$drill['date']}, {$drill['status']}" : 'never'));
            $report['healthy'] ? $this->info('Backups are healthy.') : $this->error('Backups need attention.');
        }

        return $report['healthy'] ? self::SUCCESS : self::FAILURE;
    }
}
