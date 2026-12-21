<?php

namespace App\Core\Backup;

use Illuminate\Support\Str;

/** Finds backup files by their readable header. The restore still verifies whatever is chosen. */
class BackupFiles
{
    /**
     * Newest first.
     *
     * @return array<string, list<array{path: string, backup_id: string, taken_at: string, recorded: bool}>> by tenant id, or 'control'
     */
    public static function in(string $folder): array
    {
        if (! is_dir($folder)) {
            throw new BackupFailed('The backup folder does not exist.');
        }
        $files = [];
        foreach (scandir($folder) ?: [] as $name) {
            if (! str_ends_with($name, '.rmsb')) {
                continue;
            }
            try {
                $header = BackupReader::peek($folder.DIRECTORY_SEPARATOR.$name);
            } catch (BackupFailed) {
                continue; // Not one of ours, or cut off.
            }
            if (Str::isUuid($header['backup_id'] ?? null)) {
                $files[] = ['path' => $folder.DIRECTORY_SEPARATOR.$name, 'backup_id' => $header['backup_id'],
                    'database' => (string) ($header['tenant_id'] ?? 'control'), 'taken_at' => (string) ($header['taken_at'] ?? '')];
            }
        }
        $recorded = BackupRecord::query()->whereKey(array_column($files, 'backup_id'))->where('status', 'succeeded')->pluck('id')->flip();
        usort($files, fn ($a, $b) => [$b['taken_at'], $b['backup_id']] <=> [$a['taken_at'], $a['backup_id']]);

        $found = [];
        foreach ($files as $file) {
            $found[$file['database']][] = ['recorded' => isset($recorded[$file['backup_id']])] + $file;
        }

        return $found;
    }
}
