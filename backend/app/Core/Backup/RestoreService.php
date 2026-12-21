<?php

namespace App\Core\Backup;

use App\Core\Platform\PlatformAudit;
use App\Core\Tenant\Tenant;
use App\Core\Tenant\TenantDatabase;
use App\Core\Tenant\TenantManager;
use App\Core\Tenant\TenantProvisioner;
use App\Core\Tenant\TenantStatus;
use App\Modules\Customers\CustomerService;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * A restore always goes into a new database. The live one is only left behind, by moving the tenant's pointer;
 * it is never overwritten or dropped here (docs/m9-spec.md area 1).
 */
class RestoreService
{
    public const DRILL_PREFIX = 'rms_drill_';

    /** @var (Closure(string): void)|null called as each step starts: progress output, and failure tests */
    public ?Closure $onStep = null;

    private string $step = 'verify';

    public function __construct(
        private PgTools $tools,
        private DatabaseLock $lock,
        private TenantProvisioner $provisioner,
        private BackupService $backups,
        private TenantManager $tenants,
    ) {}

    /** Decrypt to the end and check that pg_restore can read the content. Writes nothing. */
    public function verify(string $file, string $privateKey): BackupReader
    {
        $result = null;
        $this->tools->checkList(function (Closure $sink) use ($file, $privateKey, &$result) {
            $result = BackupReader::read($file, $privateKey, $sink);
        });

        return $result;
    }

    /** Restore one tenant on a running system, then switch it to the restored database. */
    public function tenant(Tenant $tenant, string $file, string $privateKey, ?string $sha256 = null, bool $skipSafetyBackup = false): RestoreRecord
    {
        return $this->recorded('restore', $tenant, $file, function (RestoreRecord $record) use ($tenant, $file, $privateKey, $sha256, $skipSafetyBackup) {
            $this->at('verify');
            $backup = $this->accept($file, $privateKey, $tenant->id, $sha256);

            $this->at('suspended');
            if ($tenant->refresh()->status !== TenantStatus::Suspended) {
                throw new BackupFailed("Suspend the tenant first: rms:tenant:status {$tenant->slug} suspended");
            }
            $old = $tenant->database()->firstOrFail();
            $this->requireSameServer($old);

            $this->at('sessions');
            $this->waitForSessions($old->database_name);

            $this->at('safety_backup');
            $safety = $skipSafetyBackup ? null : $this->backups->backup($tenant)->id;

            $new = $this->target($old, config('rms.tenant_prefix').str_replace('-', '', $tenant->id).'_r'.now('UTC')->format('YmdHis'));
            $checks = ['safety_backup_id' => $safety, 'old_database' => $old->database_name, 'new_database' => $new->database_name];
            $record->update(['checks' => $checks]);

            $this->intoNew($new, function () use ($record, $tenant, $file, $privateKey, $backup, $old, $new, $checks) {
                $checks += $this->load($new, $file, $privateKey, $backup, $old);

                $this->at('switch');
                DB::connection('control')->transaction(function () use ($record, $tenant, $backup, $old, $new, $checks) {
                    $status = Tenant::query()->lockForUpdate()->findOrFail($tenant->id)->status;
                    $moved = TenantDatabase::query()->whereKey($old->id)->where('database_name', $old->database_name)
                        ->update(['database_name' => $new->database_name]);
                    if ($moved !== 1 || $status !== TenantStatus::Suspended) {
                        throw new BackupFailed('The tenant changed while it was being restored.');
                    }
                    $this->finish($record, $tenant, $backup, $checks);
                });
            });

            // The restore is complete: a failure from here on must not report it as failed.
            rescue(fn () => Cache::forget("platform:tenant-stats:{$tenant->id}"));
            $this->backups->controlAfterChange();
        });
    }

    /**
     * New-server recovery: recreate one tenant's role and database under its stored name.
     * The pointer must already be on this server (movePointers).
     */
    public function tenantOnNewServer(Tenant $tenant, string $file, string $privateKey, ?string $sha256 = null): RestoreRecord
    {
        return $this->recorded('restore', $tenant, $file, function (RestoreRecord $record) use ($tenant, $file, $privateKey, $sha256) {
            $pointer = $tenant->database()->firstOrFail();
            $this->requireSameServer($pointer);
            $this->at('verify');
            $backup = $this->accept($file, $privateKey, $tenant->id, $sha256);

            $this->intoNew($pointer, function () use ($record, $tenant, $file, $privateKey, $backup, $pointer) {
                $checks = ['new_database' => $pointer->database_name] + $this->load($pointer, $file, $privateKey, $backup);
                DB::connection('control')->transaction(fn () => $this->finish($record, $tenant, $backup, $checks));
            });
        });
    }

    /** Point every tenant at the server this application uses, all at once and before any tenant is restored. */
    public function movePointers(string $host, int $port): int
    {
        $this->requireSameServer(new TenantDatabase(['host' => $host, 'port' => $port]));

        return TenantDatabase::query()->where(fn ($q) => $q->where('host', '<>', $host)->orWhere('port', '<>', $port))
            ->update(['host' => $host, 'port' => $port]);
    }

    /**
     * Restore control into an existing empty database on the configured server.
     *
     * @return array{tenants: int, unreadable: int}
     */
    public function control(string $file, string $database, string $privateKey, ?string $sha256 = null): array
    {
        $config = ['database' => $database] + config('database.connections.control');
        $this->step = 'lock';

        try {
            return $this->lock->run('control', fn () => BackupService::withConnection($config, function (Connection $db) use ($file, $privateKey, $sha256, $config) {
                $this->at('verify');
                $this->requireEmpty($db);
                $backup = $this->verify($file, $privateKey);
                $this->checkHeader($backup, null);
                $this->checkHash($backup, $sha256);

                $started = now();
                $this->restoreData($config, $file, $privateKey, $backup);
                $this->at('compare');
                $this->compare($backup, $db);

                $this->at('clean_up');

                return $db->transaction(function () use ($db, $backup, $file, $started) {
                    foreach (['platform_access_tokens', 'cache', 'cache_locks'] as $table) {
                        $db->table($table)->delete();
                    }
                    if ($db->getSchemaBuilder()->hasTable('platform_login_challenges')) { // not in backups from before 2FA
                        $db->table('platform_login_challenges')->delete();
                    }
                    // Inside its own snapshot this backup was still running.
                    $db->table('platform_backup_records')->where('id', $backup->header['backup_id'])->where('status', 'running')->update([
                        'status' => 'succeeded', 'file_name' => basename($file), 'size_bytes' => $backup->size, 'sha256' => $backup->sha256,
                        'schema_version' => $backup->header['schema_version'], 'finished_at' => $started]);
                    $credentials = $this->credentials($db);
                    $db->table('platform_restore_records')->insert(['id' => (string) Str::uuid7(), 'backup_id' => $backup->header['backup_id'],
                        'kind' => 'restore', 'status' => 'succeeded', 'checks' => json_encode(['compared' => true] + $credentials),
                        'started_at' => $started, 'finished_at' => now(), 'operator' => self::operator()]);

                    return $credentials;
                });
            }));
        } catch (Throwable $e) {
            Redact::log('Control restore failed', $this->step, $e);
            throw BackupFailed::from($e, $this->step);
        }
    }

    /** Restore into a throw-away database beside the live one, run every check, then drop only that database. */
    public function drill(?Tenant $tenant, string $file, string $privateKey): RestoreRecord
    {
        return $this->recorded('drill', $tenant, $file, function (RestoreRecord $record) use ($tenant, $file, $privateKey) {
            $this->at('verify');
            $backup = $this->accept($file, $privateKey, $tenant?->id, null);
            $name = self::DRILL_PREFIX.str_replace('-', '', $record->id);

            if ($tenant) {
                $live = $tenant->database()->firstOrFail();
                $this->requireSameServer($live);
                $target = $this->target($live, $name);
                $checks = $this->intoNew($target, fn () => $this->load($target, $file, $privateKey, $backup), alwaysDrop: true);
            } else {
                $checks = $this->drillControl($name, $file, $privateKey, $backup);
            }
            $record->update(['status' => 'succeeded', 'finished_at' => now(), 'checks' => $checks]);
        });
    }

    private function drillControl(string $name, string $file, string $privateKey, BackupReader $backup): array
    {
        $this->at('create_database');
        DB::connection('provisioner')->unprepared("CREATE DATABASE \"{$name}\" ENCODING 'UTF8' TEMPLATE template0");
        try {
            DB::connection('provisioner')->unprepared("REVOKE ALL ON DATABASE \"{$name}\" FROM PUBLIC");
            $config = ['database' => $name] + config('database.connections.control');
            $this->restoreData($config, $file, $privateKey, $backup);

            return BackupService::withConnection($config, function (Connection $db) use ($backup) {
                $this->at('compare');
                $this->compare($backup, $db);
                $this->at('credentials');
                $credentials = $this->credentials($db);
                if ($credentials['unreadable'] > 0) {
                    throw new BackupFailed('Some tenant credentials cannot be decrypted with this APP_KEY.');
                }

                return ['compared' => true] + $credentials;
            });
        } finally {
            $this->drop($name);
        }
    }

    /** Full verification, then "is this the right file": tenant, APP_KEY, version, and the recorded or typed hash. */
    private function accept(string $file, string $privateKey, ?string $tenantId, ?string $sha256): BackupReader
    {
        $backup = $this->verify($file, $privateKey);
        $this->checkHeader($backup, $tenantId);

        // Anyone holding the public key can make a valid file, so the hash must come from our record or from a person.
        $recorded = BackupRecord::query()->where('status', 'succeeded')->find($backup->header['backup_id'])?->sha256;
        if (($recorded ?? $sha256) === null) {
            throw new BackupFailed('This backup is not in the records. Check where it came from, then pass its --sha256.');
        }
        $this->checkHash($backup, $recorded);
        $this->checkHash($backup, $sha256);

        return $backup;
    }

    private function checkHash(BackupReader $backup, ?string $expected): void
    {
        if ($expected !== null && ! hash_equals(strtolower($expected), $backup->sha256)) {
            throw new BackupFailed('The SHA-256 of this file is not the expected one.');
        }
    }

    private function checkHeader(BackupReader $backup, ?string $tenantId): void
    {
        $header = $backup->header;
        if (($header['format'] ?? null) !== 1) {
            throw new BackupFailed('This backup was made by a newer version of RMS.');
        }
        if (($header['tenant_id'] ?? null) !== $tenantId) {
            throw new BackupFailed($tenantId ? 'This backup belongs to another database, not to this tenant.' : 'This is not a backup of the control database.');
        }
        if (($header['app_key_id'] ?? null) !== Keys::appKeyId()) {
            throw new BackupFailed('This backup was made with a different APP_KEY. Put the original APP_KEY in place first.');
        }
        if (! is_file(database_path('migrations/'.($tenantId ? 'tenant' : 'control').'/'.basename((string) ($header['schema_version'] ?? '')).'.php'))) {
            throw new BackupFailed('This backup was made by a newer version of RMS. Install that version first.');
        }
    }

    /** Create the target, run the work, and remove the target again if the work fails. Refuses an existing database. */
    private function intoNew(TenantDatabase $target, Closure $work, bool $alwaysDrop = false): mixed
    {
        $this->at('create_database');
        if (DB::connection('provisioner')->selectOne('SELECT 1 FROM pg_database WHERE datname = ?', [$target->database_name])) {
            throw new BackupFailed('The target database already exists. Nothing was changed.');
        }
        $this->provisioner->ensureRole($target, onlyIfMissing: true);

        try {
            $this->provisioner->ensureDatabase($target);
            $result = $work();
        } catch (Throwable $e) {
            rescue(fn () => $this->drop($target->database_name)); // Keep the first error.
            throw $e;
        }
        if ($alwaysDrop) {
            $this->drop($target->database_name);
        }

        return $result;
    }

    /** Only called for a database that this run has just created. */
    private function drop(string $name): void
    {
        // A closed connection can linger for a moment; never force others out.
        for ($try = 1; ; $try++) {
            try {
                DB::connection('provisioner')->unprepared("DROP DATABASE IF EXISTS \"{$name}\"");

                return;
            } catch (QueryException $e) {
                if ($try >= 5 || $e->getCode() !== '55006') { // object_in_use; the server itself already waits 5 s
                    throw $e;
                }
            }
        }
    }

    /**
     * Fill a new tenant database and prove it: data, comparison, migrations and grants, clean-up, role checks.
     *
     * @return array<string, mixed> for the restore record
     */
    private function load(TenantDatabase $target, string $file, string $privateKey, BackupReader $backup, ?TenantDatabase $old = null): array
    {
        $config = BackupService::adminConfig($target);
        BackupService::withConnection($config, fn (Connection $db) => $this->requireEmpty($db));
        $this->restoreData($config, $file, $privateKey, $backup);

        $this->at('compare'); // Before anything changes the data.
        BackupService::withConnection($config, fn (Connection $db) => $this->compare($backup, $db));

        $this->at('migrate');
        $this->provisioner->applySchema($target);

        $this->at('clean_up');
        $anonymised = $this->cleanUp($target, $old);

        $this->at('role_checks');
        $this->checkAsTenant($target);

        return ['compared' => true, 'tables' => count($backup->facts['counts']), 'sums' => $backup->facts['sums'], 'anonymised_again' => $anonymised];
    }

    private function restoreData(array $config, string $file, string $privateKey, BackupReader $backup): void
    {
        $this->at('restore_data');
        $this->tools->restore($config, function (Closure $sink) use ($file, $privateKey, $backup) {
            if (BackupReader::read($file, $privateKey, $sink)->sha256 !== $backup->sha256) {
                throw new BackupFailed('The backup file changed while it was being restored.');
            }
        });
    }

    private function compare(BackupReader $backup, Connection $db): void
    {
        if ($differences = DatabaseFacts::differences($backup->facts, DatabaseFacts::take($db))) {
            throw new BackupFailed('The restored data does not match the backup: '.implode('; ', array_slice($differences, 0, 5)));
        }
    }

    /**
     * End every session, forget stored replies, and repeat the customer anonymisations the backup does not know about.
     *
     * @return int|string how many were repeated, or 'not_checked' when the old database is not there or not readable
     */
    private function cleanUp(TenantDatabase $new, ?TenantDatabase $old): int|string
    {
        $gone = null;
        if ($old) {
            try {
                $gone = BackupService::withConnection(BackupService::adminConfig($old), fn (Connection $db) => $db->getSchemaBuilder()->hasTable('customers')
                    ? $db->table('customers')->where('status', 'anonymised')->pluck('id')->all() : []);
            } catch (Throwable $e) {
                Redact::log('Old tenant database not readable; anonymised customers were not carried over', 'clean_up', $e);
            }
        }

        return BackupService::withConnection(BackupService::adminConfig($new), fn (Connection $db) => $db->transaction(function () use ($db, $gone) {
            $db->table('personal_access_tokens')->delete();
            $db->table('idempotency_keys')->delete();
            if ($gone === null) {
                return 'not_checked';
            }
            $again = collect($gone)->chunk(1000)->flatMap(fn ($ids) => $db->table('customers')->whereIn('id', $ids)->where('status', '<>', 'anonymised')->pluck('id'));
            $again->each(fn ($id) => CustomerService::erase($db, $id));

            return $again->count();
        }));
    }

    /** Log in as the tenant's own role: it can read, and it can change neither the schema nor history. */
    private function checkAsTenant(TenantDatabase $target): void
    {
        BackupService::withConnection($target->connectionConfig() + config('database.connections.control'), function (Connection $db) {
            $db->table('users')->count();
            foreach (['CREATE TABLE rms_restore_check (id int)', 'UPDATE audit_logs SET action = action WHERE false'] as $sql) {
                $refused = false;
                $db->beginTransaction();
                try {
                    $db->statement($sql);
                } catch (QueryException $e) {
                    $refused = $e->getCode() === '42501'; // insufficient_privilege, not some other error
                } finally {
                    $db->rollBack();
                }
                if (! $refused) {
                    throw new BackupFailed('The tenant role has more rights on the restored database than it should.');
                }
            }
        });
    }

    /** @return array{tenants: int, unreadable: int} how many tenants' stored credentials open with this APP_KEY */
    private function credentials(Connection $db): array
    {
        $rows = $db->table('tenant_database_connections')->get(['username_encrypted', 'password_encrypted']);
        $unreadable = $rows->reject(fn ($row) => rescue(fn () => decrypt($row->username_encrypted, false) !== ''
            && decrypt($row->password_encrypted, false) !== '', false, false));

        return ['tenants' => $rows->count(), 'unreadable' => $unreadable->count()];
    }

    private function requireEmpty(Connection $db): void
    {
        if (DatabaseFacts::take($db)['counts'] !== []) {
            throw new BackupFailed('The target database already has tables. Use a new, empty database.');
        }
    }

    /** Databases are created through the application's own server; a pointer to another server could be a live one. */
    private function requireSameServer(TenantDatabase $pointer): void
    {
        $server = config('database.connections.provisioner');
        if ($pointer->host !== (string) $server['host'] || (int) $pointer->port !== (int) $server['port']) {
            throw new BackupFailed('That is a different database server than this application uses (DB_HOST, DB_PORT). On a new server use rms:restore:tenants with --db-host and --db-port.');
        }
    }

    private function waitForSessions(string $database): void
    {
        $this->tenants->disconnect();
        $until = microtime(true) + (int) config('rms.backup.session_wait_seconds');
        while (DB::connection('provisioner')->selectOne('SELECT 1 FROM pg_stat_activity WHERE datname = ?', [$database])) {
            if (microtime(true) >= $until) {
                throw new BackupFailed('The tenant database is still in use. Stop what is using it and try again.');
            }
            usleep(250_000);
        }
    }

    /** Unsaved copy of a pointer with another database name. */
    private function target(TenantDatabase $live, string $name): TenantDatabase
    {
        $target = $live->replicate();
        $target->database_name = $name;

        return $target;
    }

    /** The platform API shows the audit row, so it names no database. */
    private function finish(RestoreRecord $record, Tenant $tenant, BackupReader $backup, array $checks): void
    {
        $record->update(['status' => 'succeeded', 'finished_at' => now(), 'checks' => $checks]);
        PlatformAudit::record(null, 'tenant.restored', 'tenant', $tenant->id, ['restore_id' => $record->id,
            'backup_id' => $backup->header['backup_id'], 'backup_taken_at' => $backup->header['taken_at']]);
    }

    private function recorded(string $kind, ?Tenant $tenant, string $file, Closure $work): RestoreRecord
    {
        $this->step = 'lock';
        $backupId = BackupReader::peek($file)['backup_id'] ?? null;
        $record = RestoreRecord::create(['backup_id' => Str::isUuid($backupId) ? $backupId : null, 'tenant_id' => $tenant?->id, 'kind' => $kind,
            'started_at' => now(), 'operator' => self::operator()]);

        try {
            // A drill leaves the live database alone, so the 4-hourly backup need not wait for it.
            $kind === 'drill' ? $work($record) : $this->lock->run($tenant->id ?? 'control', fn () => $work($record));

            return $record;
        } catch (Throwable $e) {
            Redact::log(ucfirst($kind).' failed', $this->step, $e);
            $record->refresh(); // A rolled-back switch leaves "succeeded" in memory.
            $record->update(['status' => 'failed', 'finished_at' => now(), 'checks' => $record->checks + ['failed_step' => $this->step]]);

            throw BackupFailed::from($e, $this->step);
        }
    }

    private function at(string $step): void
    {
        $this->step = $step;
        if ($this->onStep) {
            ($this->onStep)($step);
        }
    }

    private static function operator(): string
    {
        return Str::limit(getenv('USERNAME') ?: getenv('USER') ?: 'console', 100, '');
    }
}
