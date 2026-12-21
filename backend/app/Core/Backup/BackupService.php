<?php

namespace App\Core\Backup;

use App\Core\Tenant\Tenant;
use App\Core\Tenant\TenantDatabase;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Takes encrypted backups, one file per database, and records each attempt (docs/m9-spec.md area 1). */
class BackupService
{
    public function __construct(private PgTools $tools, private DatabaseLock $lock) {}

    /**
     * Every fully provisioned tenant, whatever its status.
     *
     * @return Collection<int, Tenant>
     */
    public static function tenants(): Collection
    {
        return Tenant::query()->whereHas('provisioning', fn ($q) => $q->where('status', 'completed'))->orderBy('slug')->get();
    }

    /** After a tenant is created or restored. Never makes that work fail: a missing backup shows in rms:backup:status. */
    public function controlAfterChange(): void
    {
        if (! BackupFolder::isConfigured()) {
            return;
        }
        try {
            $this->backup(null);
        } catch (Throwable) {
            // Already recorded and logged by backup().
        }
    }

    /** @param Tenant|null $tenant null = the control database */
    public function backup(?Tenant $tenant, string $kind = 'manual'): BackupRecord
    {
        $record = BackupRecord::create(['tenant_id' => $tenant?->id, 'kind' => $kind, 'status' => 'running',
            'app_key_id' => Keys::appKeyId(), 'started_at' => now()]);
        $step = 'config';

        try {
            $folder = BackupFolder::main();
            $publicKey = Keys::publicKey();
            $step = 'lock';
            $this->lock->run($tenant->id ?? 'control', function () use ($tenant, $record, $folder, $publicKey, &$step) {
                // We hold the lock, so any other attempt still marked as running has died.
                BackupRecord::query()->where('tenant_id', $tenant?->id)->where('status', 'running')->whereKeyNot($record->id)
                    ->where('started_at', '<=', $record->started_at)
                    ->update(['status' => 'failed', 'failed_step' => 'interrupted', 'finished_at' => now()]);
                $this->write($tenant, $record, $folder, $publicKey, $step);
            });
        } catch (Throwable $e) {
            $failure = BackupFailed::from($e, $step);
            Redact::log('Backup failed', $step, $e);
            $record->update(['status' => 'failed', 'failed_step' => $step, 'finished_at' => now()]);

            throw $failure;
        }

        return $record;
    }

    private function write(?Tenant $tenant, BackupRecord $record, string $folder, string $publicKey, string &$step): void
    {
        $step = 'connect';
        $config = $tenant ? self::adminConfig($tenant->database()->firstOrFail()) : config('database.connections.control');
        $name = sprintf('%s_%s_%s.rmsb', $tenant ? "tenant-{$tenant->id}" : 'control', $record->started_at->copy()->utc()->format('Ymd\THis\Z'), $record->id);
        $path = $folder.DIRECTORY_SEPARATOR.$name;

        $done = self::withConnection($config, function (Connection $db) use ($tenant, $record, $publicKey, $config, $path, &$step) {
            // The facts and pg_dump read the same snapshot, which lives as long as this transaction.
            $db->unprepared('BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY');
            $snapshot = $db->selectOne('SELECT pg_export_snapshot() AS id')->id;
            $schema = $db->selectOne('SELECT max(migration) AS m FROM migrations')->m;
            $takenAt = now('UTC')->toIso8601ZuluString('microsecond');
            $step = 'facts';
            $facts = DatabaseFacts::take($db);

            $step = 'dump';
            $writer = new BackupWriter("{$path}.partial", $publicKey, [
                'format' => 1, 'backup_id' => $record->id, 'tenant_id' => $tenant?->id, 'schema_version' => $schema,
                'app_key_id' => $record->app_key_id, 'taken_at' => $takenAt,
            ], $facts);
            try {
                $this->tools->dump($config, $snapshot, fn (string $data) => $writer->add($data));
                $step = 'write';
                $done = $writer->finish();
                if (! @rename("{$path}.partial", $path)) {
                    throw new BackupFailed('The finished backup file could not be renamed.');
                }
            } catch (Throwable $e) {
                $writer->abort();
                throw $e;
            }
            $db->unprepared('COMMIT');

            return $done + ['schema' => $schema];
        });

        $step = 'record';
        $record->update(['status' => 'succeeded', 'copy_status' => $this->copy($path, $done['sha256']), 'file_name' => $name,
            'size_bytes' => $done['size'], 'sha256' => $done['sha256'], 'schema_version' => $done['schema'], 'finished_at' => now()]);
    }

    /** A failed copy does not undo a good backup; the exit code and rms:backup:status report it. */
    private function copy(string $path, string $sha256): string
    {
        $partial = null;
        try {
            $folder = BackupFolder::copy();
            if ($folder === null) {
                return 'not_configured';
            }
            $target = $folder.DIRECTORY_SEPARATOR.basename($path);
            $partial = "{$target}.partial";
            if (! @copy($path, $partial) || hash_file('sha256', $partial) !== $sha256 || ! @rename($partial, $target)) {
                throw new BackupFailed('The copy in the second location is missing or different.');
            }

            return 'succeeded';
        } catch (Throwable $e) {
            Redact::log('Backup copy failed', 'copy', $e);
            if ($partial !== null && is_file($partial)) {
                @unlink($partial);
            }

            return 'failed';
        }
    }

    /** Admin credentials for the database a pointer names. */
    public static function adminConfig(TenantDatabase $pointer): array
    {
        return ['host' => $pointer->host, 'port' => $pointer->port, 'database' => $pointer->database_name] + config('database.connections.control');
    }

    /** Run something on its own short-lived connection. */
    public static function withConnection(array $config, Closure $work): mixed
    {
        $name = 'rms_backup_'.bin2hex(random_bytes(4));
        try {
            return $work(DB::connectUsing($name, $config, true));
        } finally {
            DB::purge($name);
            config()->offsetUnset("database.connections.{$name}");
        }
    }
}
