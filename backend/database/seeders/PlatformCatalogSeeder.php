<?php

namespace Database\Seeders;

use Illuminate\Database\Connection;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Modules, their dependencies and the plans. Safe to run repeatedly. */
class PlatformCatalogSeeder extends Seeder
{
    private const MODULES = [
        'foundation' => ['Business, branch and access control', []],
        'menu' => ['Food and menu management', ['foundation']],
        'tables' => ['Floors and tables', ['foundation']],
        'pos' => ['POS, orders and payments', ['menu']],
        'kds' => ['Kitchen Display System', ['pos']],
        'inventory' => ['Basic inventory', ['foundation']],
        'customers' => ['Customers', ['foundation']],
        'reports' => ['Reports', ['pos']],
        'qr' => ['QR table ordering', ['pos', 'tables']],
        'reservations' => ['Reservations and waitlist', ['tables']],
        'online_ordering' => ['Online ordering (pickup and delivery)', ['pos']],
        'kiosk' => ['Self-service kiosk', ['pos']],
    ];

    private const PLANS = [
        'starter' => ['Starter', ['foundation', 'menu', 'tables', 'pos', 'reports']],
        'standard' => ['Standard', ['foundation', 'menu', 'tables', 'pos', 'kds', 'inventory', 'customers', 'reports', 'qr', 'reservations', 'online_ordering', 'kiosk']],
    ];

    /** Platform operator permissions (docs/m8-spec.md); `name` holds the code. */
    private const PLATFORM_PERMISSIONS = [
        'platform.tenants.view' => 'View tenants',
        'platform.tenants.manage' => 'Create tenants, change status, plan and modules',
        'platform.plans.view' => 'View plans and modules',
        'platform.audit.view' => 'View the platform audit log',
        'platform.backups.view' => 'View backup status',
    ];

    private const PLATFORM_ROLES = [
        'Platform Admin' => ['platform.tenants.view', 'platform.tenants.manage', 'platform.plans.view', 'platform.audit.view', 'platform.backups.view'],
        'Platform Support' => ['platform.tenants.view', 'platform.plans.view', 'platform.audit.view', 'platform.backups.view'],
    ];

    public function run(): void
    {
        $db = DB::connection('control');
        $this->platformAccess($db);

        foreach (self::MODULES as $code => [$name]) {
            $this->upsert($db, 'platform_modules', $code, ['name' => $name]);
        }
        $moduleIds = $db->table('platform_modules')->pluck('id', 'code');

        foreach (self::MODULES as $code => [, $requires]) {
            foreach ($requires as $required) {
                $db->table('module_dependencies')->insertOrIgnore([
                    'module_id' => $moduleIds[$code],
                    'required_module_id' => $moduleIds[$required],
                ]);
            }
        }

        foreach (self::PLANS as $code => [$name, $modules]) {
            $this->upsert($db, 'subscription_plans', $code, ['name' => $name]);
            $planId = $db->table('subscription_plans')->where('code', $code)->value('id');
            foreach ($modules as $module) {
                $db->table('plan_modules')->insertOrIgnore(['plan_id' => $planId, 'module_id' => $moduleIds[$module]]);
            }
        }
    }

    private function platformAccess(Connection $db): void
    {
        foreach ([['platform_permissions', self::PLATFORM_PERMISSIONS], ['platform_roles', array_map(fn () => null, self::PLATFORM_ROLES)]] as [$table, $rows]) {
            foreach ($rows as $name => $description) {
                if (! $db->table($table)->where('name', $name)->exists()) {
                    $db->table($table)->insert(['id' => (string) Str::uuid7(), 'name' => $name, 'description' => $description, 'created_at' => now(), 'updated_at' => now()]);
                }
            }
        }
        $permissionIds = $db->table('platform_permissions')->pluck('id', 'name');

        foreach (self::PLATFORM_ROLES as $role => $codes) {
            $roleId = $db->table('platform_roles')->where('name', $role)->value('id');
            foreach ($codes as $code) {
                $db->table('platform_role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionIds[$code]]);
            }
        }
    }

    private function upsert(Connection $db, string $table, string $code, array $values): void
    {
        if ($db->table($table)->where('code', $code)->exists()) {
            $db->table($table)->where('code', $code)->update($values + ['updated_at' => now()]);

            return;
        }

        $db->table($table)->insert($values + ['id' => (string) Str::uuid7(), 'code' => $code, 'created_at' => now(), 'updated_at' => now()]);
    }
}
