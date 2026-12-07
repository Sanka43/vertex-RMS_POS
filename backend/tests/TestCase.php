<?php

namespace Tests;

use App\Core\Tenant\Tenant;
use App\Core\Tenant\TenantManager;
use App\Core\Tenant\TenantProvisioner;
use Database\Seeders\PlatformCatalogSeeder;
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

        foreach ($db->select('SELECT datname FROM pg_database WHERE datname LIKE ?', [$like]) as $row) {
            $db->unprepared("DROP DATABASE \"{$row->datname}\" WITH (FORCE)");
        }
        foreach ($db->select('SELECT rolname FROM pg_roles WHERE rolname LIKE ?', [$like]) as $row) {
            $db->unprepared("DROP ROLE \"{$row->rolname}\"");
        }
    }
}
