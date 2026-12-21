<?php

namespace App\Core\Backup;

/** The backup folder and the optional second location, with the file naming rule. */
class BackupFolder
{
    public const NAME = '/^(control|tenant-[0-9a-f-]{36})_\d{8}T\d{6}Z_[0-9a-f-]{36}\.rmsb$/';

    public static function isConfigured(): bool
    {
        return (string) config('rms.backup.path') !== '' && (string) config('rms.backup.public_key') !== '';
    }

    public static function main(): string
    {
        $path = (string) config('rms.backup.path');
        if ($path === '') {
            throw new BackupFailed('RMS_BACKUP_PATH is not set.', 'config');
        }

        return self::usable($path, 'RMS_BACKUP_PATH');
    }

    /** Null when no second location is configured. A configured folder that is missing (an unmounted disk) is an error. */
    public static function copy(): ?string
    {
        $path = (string) config('rms.backup.copy_path');
        if ($path === '') {
            return null;
        }
        $copy = self::usable($path, 'RMS_BACKUP_COPY_PATH');
        if ($copy === self::main()) {
            throw new BackupFailed('RMS_BACKUP_COPY_PATH is the same folder as RMS_BACKUP_PATH.', 'config');
        }

        return $copy;
    }

    /** Backups and keys must not end up in git or in a web-served folder. */
    public static function isInsideProject(string $path): bool
    {
        $normal = fn (string $p) => rtrim(str_replace('\\', '/', PHP_OS_FAMILY === 'Windows' ? strtolower($p) : $p), '/').'/';
        $roots = [(string) realpath(base_path())];
        if (file_exists(dirname(base_path()).'/.git')) {
            $roots[] = (string) realpath(dirname(base_path()));
        }
        foreach ($roots as $root) {
            if (str_starts_with($normal($path), $normal($root))) {
                return true;
            }
        }

        return false;
    }

    private static function usable(string $path, string $setting): string
    {
        $real = realpath($path);
        if ($real === false || ! is_dir($real)) {
            throw new BackupFailed("The {$setting} folder does not exist.", 'config');
        }
        if (self::isInsideProject($real)) {
            throw new BackupFailed("{$setting} must be outside the project folder.", 'config');
        }

        return $real;
    }
}
