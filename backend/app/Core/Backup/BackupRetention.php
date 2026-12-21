<?php

namespace App\Core\Backup;

use Illuminate\Support\Collection;

/** Keep everything for some days, then one per day, then one per week; never remove the newest few of a database. */
class BackupRetention
{
    /** @return Collection<int, BackupRecord> backups that may go, for all databases */
    public function expired(): Collection
    {
        return BackupRecord::query()->where('status', 'succeeded')->whereNull('pruned_at')
            ->orderByDesc('started_at')->orderByDesc('id')->get()->toBase()
            ->groupBy(fn (BackupRecord $r) => $r->tenant_id ?? 'control')
            ->flatMap(fn (Collection $records) => $this->expiredOf($records))->values();
    }

    /** @param Collection<int, BackupRecord> $records newest first */
    private function expiredOf(Collection $records): Collection
    {
        $keep = config('rms.backup');
        $days = $weeks = [];

        return $records->values()->filter(function (BackupRecord $r, int $i) use ($keep, &$days, &$weeks) {
            $at = $r->started_at->copy()->utc();
            [$day, $week] = [$at->toDateString(), $at->format('o-W')];
            $newestOfDay = ! isset($days[$day]);
            $newestOfWeek = ! isset($weeks[$week]);
            $days[$day] = $weeks[$week] = true;

            return ! ($i < $keep['keep_min']
                || $at->gte(now()->subDays($keep['keep_all_days']))
                || ($newestOfDay && $at->gte(now()->subDays($keep['keep_daily_days'])))
                || ($newestOfWeek && $at->gte(now()->subWeeks($keep['keep_weekly_weeks']))));
        });
    }

    /** Delete the expired files in both locations. Stops if a location is missing, so nothing is marked wrongly. */
    public function prune(): int
    {
        $folders = array_filter([BackupFolder::main(), BackupFolder::copy()]);
        $removed = 0;

        foreach ($this->expired() as $record) {
            if (! preg_match(BackupFolder::NAME, (string) $record->file_name)) {
                throw new BackupFailed('A backup record has an unexpected file name. Nothing more was removed.', 'prune');
            }
            foreach ($folders as $folder) {
                $path = $folder.DIRECTORY_SEPARATOR.$record->file_name;
                if (is_file($path) && ! @unlink($path)) {
                    throw new BackupFailed('A backup file could not be removed.', 'prune');
                }
            }
            $record->update(['pruned_at' => now()]);
            $removed++;
        }

        // Files a killed process left behind. A day is far longer than any backup takes.
        foreach ($folders as $folder) {
            foreach (scandir($folder) ?: [] as $name) {
                $path = $folder.DIRECTORY_SEPARATOR.$name;
                if (str_ends_with($name, '.partial') && preg_match(BackupFolder::NAME, substr($name, 0, -8)) && filemtime($path) < now()->subDay()->timestamp) {
                    @unlink($path);
                }
            }
        }

        return $removed;
    }
}
