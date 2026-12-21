<?php

namespace App\Core\Backup;

use Closure;

/**
 * Runs pg_dump and pg_restore with the data on pipes, so plain data never touches disk.
 * Connection details go through the process environment, never the command line.
 */
class PgTools
{
    /**
     * @param  array<string, mixed>  $connection  Laravel connection config
     * @param  Closure(string): void  $sink
     */
    public function dump(array $connection, string $snapshot, Closure $sink): void
    {
        $this->run('pg_dump', ['--format=custom', '--no-password', "--snapshot={$snapshot}"], $connection, function ($in, $out) use ($sink) {
            fclose($in);
            while (($data = stream_get_contents($out, BackupWriter::CHUNK)) !== false && $data !== '') {
                $sink($data);
            }
        }, 'dump');
    }

    /**
     * Restore into an existing empty database, all or nothing.
     *
     * @param  array<string, mixed>  $connection
     * @param  Closure(Closure(string): void): void  $source  called with the function that accepts the dump
     */
    public function restore(array $connection, Closure $source): void
    {
        $this->run('pg_restore', ['--format=custom', '--no-password', '--no-owner', '--no-acl', '--exit-on-error', '--single-transaction',
            "--dbname={$connection['database']}"], $connection, function ($in, $out) use ($source) {
                $source(function (string $data) use ($in) {
                    if (! self::write($in, $data)) {
                        throw new BackupFailed('pg_restore stopped before the end of the backup.', 'restore_data');
                    }
                });
                fclose($in);
            }, 'restore_data');
    }

    /**
     * Check that pg_restore can read the dump's table of contents. It stops reading early, which is not an error.
     *
     * @param  Closure(Closure(string): void): void  $source
     */
    public function checkList(Closure $source): void
    {
        $this->run('pg_restore', ['--format=custom', '--list'], [], function ($in, $out) use ($source) {
            $open = true;
            $source(function (string $data) use ($in, &$open) {
                $open = $open && self::write($in, $data);
            });
            fclose($in);
        }, 'verify', discardOutput: true);
    }

    private static function write($pipe, string $data): bool
    {
        while ($data !== '') {
            $n = @fwrite($pipe, $data);
            if (! $n) {
                return false;
            }
            $data = substr($data, $n);
        }

        return true;
    }

    private function run(string $tool, array $arguments, array $connection, Closure $talk, string $step, bool $discardOutput = false): void
    {
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $errors = tmpfile(); // Deleted on close. Reading two pipes at once can deadlock on Windows.
        $process = @proc_open(
            [$this->binary($tool), ...$arguments],
            [['pipe', 'rb'], $tool === 'pg_dump' && ! $discardOutput ? ['pipe', 'wb'] : ['file', $null, 'w'], $errors],
            $pipes, null, $this->environment($connection),
        );

        if (! is_resource($process)) {
            throw new BackupFailed("{$tool} could not be started. Set RMS_PG_BIN to the folder of the PostgreSQL 17 tools.", $step);
        }

        $failure = null;
        try {
            $talk($pipes[0], $pipes[1] ?? null);
        } catch (\Throwable $e) {
            $failure = $e;
            proc_terminate($process); // Before closing stdin: a cut-off restore must never reach COMMIT.
        }
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        $exit = proc_close($process);
        rewind($errors);
        $output = Redact::toolOutput((string) stream_get_contents($errors, 65536), $connection);
        fclose($errors);

        if ($failure || $exit !== 0) {
            if ($output !== '') {
                logger()->error("{$tool} failed", ['step' => $step, 'exit' => $exit, 'output' => $output]);
            }
            throw $failure ?? new BackupFailed("{$tool} failed at step '{$step}'. The log has the details.", $step);
        }
    }

    private function binary(string $tool): string
    {
        $windows = PHP_OS_FAMILY === 'Windows';
        $folder = config('rms.backup.pg_bin') ?: ($windows ? 'C:/Program Files/PostgreSQL/17/bin' : null);

        return ($folder ? rtrim($folder, '/\\').DIRECTORY_SEPARATOR : '').$tool.($windows ? '.exe' : '');
    }

    /** Only what the tools need: the application's own environment holds APP_KEY and other secrets. */
    private function environment(array $connection): array
    {
        $keep = array_filter(array_intersect_key(getenv(), array_flip(['PATH', 'Path', 'SystemRoot', 'SYSTEMROOT', 'TEMP', 'TMP', 'TMPDIR', 'HOME', 'APPDATA', 'LANG', 'LC_ALL'])));

        return $keep + ($connection ? [
            'PGHOST' => (string) $connection['host'],
            'PGPORT' => (string) $connection['port'],
            'PGUSER' => (string) $connection['username'],
            'PGPASSWORD' => (string) $connection['password'],
            'PGDATABASE' => (string) $connection['database'],
            'PGSSLMODE' => (string) ($connection['sslmode'] ?? 'prefer'),
            'PGCLIENTENCODING' => 'UTF8',
            'PGCONNECT_TIMEOUT' => '10',
            'PGAPPNAME' => 'rms-backup',
        ] : []);
    }
}
