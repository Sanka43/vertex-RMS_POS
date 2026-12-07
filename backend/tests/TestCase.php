<?php

namespace Tests;

use App\Core\Tenant\Tenant;
use App\Core\Tenant\TenantManager;
use App\Core\Tenant\TenantProvisioner;
use Database\Seeders\PlatformCatalogSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /** Fresh control database. Tenant databases are real, so no wrapping transaction. */
    public function resetPlatform(): void
    {
        if (! str_ends_with(config('database.connections.control.database'), '_test')) {
            throw new RuntimeException('Tests refuse to run against a non-test database.');
        }

        Artisan::call('migrate:fresh', ['--database' => 'control', '--path' => 'database/migrations/control', '--force' => true]);
        $this->seed(PlatformCatalogSeeder::class);
    }

    public function newTenant(string $name, string $plan = 'standard'): Tenant
    {
        $provisioner = app(TenantProvisioner::class);
        $tenant = $provisioner->register($name, null, $plan);
        $provisioner->provision($tenant);

        return $tenant->refresh();
    }

    /** Drop only what the tests created: the test prefix is distinct from real tenants. */
    public function dropTestTenants(): void
    {
        $prefix = config('rms.tenant_prefix');

        if (! str_starts_with($prefix, 'rms_test_')) {
            throw new RuntimeException('Unexpected tenant prefix in tests.');
        }

        app(TenantManager::class)->disconnect();
        $db = DB::connection('provisioner');
        $like = str_replace('_', '\\_', $prefix).'%';

        // Purged PDO handles close asynchronously, so a tenant-role backend can still be alive here.
        // rms_admin is not a superuser and may only terminate backends of roles it is a member of;
        // on PG16+ the creating role holds ADMIN OPTION, so it can grant itself membership first.
        foreach ($db->select('SELECT rolname FROM pg_roles WHERE rolname LIKE ?', [$like]) as $row) {
            $db->unprepared("GRANT \"{$row->rolname}\" TO CURRENT_USER WITH INHERIT TRUE");
        }
        foreach ($db->select('SELECT datname FROM pg_database WHERE datname LIKE ?', [$like]) as $row) {
            $this->dropDatabaseForce($db, $row->datname);
        }
        foreach ($db->select('SELECT rolname FROM pg_roles WHERE rolname LIKE ?', [$like]) as $row) {
            $db->unprepared("DROP ROLE \"{$row->rolname}\"");
        }
    }

    /**
     * Backends on the database may belong to any role (and new ones can appear while purged PDO
     * handles finish closing), so grant membership in every role that holds one, then retry.
     */
    private function dropDatabaseForce($db, string $datname): void
    {
        for ($attempt = 1; ; $attempt++) {
            $holders = $db->select(
                'SELECT DISTINCT a.usename FROM pg_stat_activity a
                 JOIN pg_roles r ON r.rolname = a.usename
                 WHERE a.datname = ? AND a.pid <> pg_backend_pid() AND NOT r.rolsuper
                   AND NOT pg_has_role(CURRENT_USER, r.oid, \'USAGE\')',
                [$datname]
            );
            foreach ($holders as $h) {
                try {
                    $db->unprepared("GRANT \"{$h->usename}\" TO CURRENT_USER WITH INHERIT TRUE");
                } catch (\Throwable) {
                    // Not grantable by us; FORCE below will report it if it still matters.
                }
            }

            try {
                $db->unprepared("DROP DATABASE \"{$datname}\" WITH (FORCE)");

                return;
            } catch (QueryException $e) {
                if ($attempt >= 5 || ! str_contains($e->getMessage(), 'permission denied to terminate')) {
                    throw $e;
                }
                usleep(200_000);
            }
        }
    }
}
