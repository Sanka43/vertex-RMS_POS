<?php

namespace App\Core\Tenant;

use App\Core\Authorization\PermissionCatalog;
use App\Core\Backup\BackupService;
use App\Core\Backup\DatabaseLock;
use App\Core\Licensing\SubscriptionService;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Creates a tenant's database and restricted role step by step.
 * Every step is safe to repeat, so a failed run is resumed with provision().
 */
class TenantProvisioner
{
    /** History tables the application may add to but never rewrite. */
    private const APPEND_ONLY = ['audit_logs', 'login_history', 'order_line_modifiers', 'order_status_history', 'bill_lines', 'bill_taxes', 'refunds', 'refund_lines', 'kitchen_ticket_events', 'stock_movements', 'stock_adjustment_items', 'wastage_records', 'wastage_items', 'loyalty_transactions', 'petty_cash_movements', 'online_order_events'];

    private const STEPS = ['create_role', 'create_database', 'migrate', 'subscribe', 'activate'];

    public function __construct(private SubscriptionService $subscriptions, private PermissionCatalog $permissions, private DatabaseLock $lock) {}

    public function register(string $name, ?string $slug = null, ?string $planCode = null): Tenant
    {
        $planCode ??= config('rms.default_plan');
        $this->subscriptions->plan($planCode); // fail before creating anything

        return DB::connection('control')->transaction(function () use ($name, $slug, $planCode) {
            $tenant = Tenant::create([
                'tenant_code' => 'T'.strtoupper(Str::random(8)),
                'name' => $name,
                'slug' => $slug ?: Str::slug($name),
                'status' => TenantStatus::Provisioning,
            ]);
            $identifier = config('rms.tenant_prefix').str_replace('-', '', $tenant->id);

            $tenant->database()->create([
                'host' => config('database.connections.control.host'),
                'port' => (int) config('database.connections.control.port'),
                'database_name' => $identifier,
                'username_encrypted' => $identifier,
                'password_encrypted' => bin2hex(random_bytes(24)),
                'ssl_mode' => config('database.connections.control.sslmode'),
            ]);
            $tenant->provisioning()->create(['plan_code' => $planCode]);

            return $tenant;
        });
    }

    public function provision(Tenant $tenant): void
    {
        $job = $tenant->provisioning()->firstOrFail();
        $wasComplete = $job->status === 'completed';

        foreach (self::STEPS as $step) {
            if (in_array($step, $job->completed_steps, true)) {
                continue;
            }

            $job->update(['status' => 'running', 'step' => $step, 'error_message' => null]);

            try {
                $this->{$step === 'migrate' ? 'migrate' : Str::camel("run_{$step}")}($tenant, $job);
            } catch (Throwable $e) {
                $password = $tenant->database()->first()?->password_encrypted;
                $message = $password ? str_replace($password, '[redacted]', $e->getMessage()) : $e->getMessage();
                $job->update(['status' => 'failed', 'error_message' => Str::limit($message, 1000)]);

                throw new ProvisioningFailed("Provisioning failed at step '{$step}': {$message}");
            }

            $job->update(['completed_steps' => [...$job->completed_steps, $step]]);
        }

        $job->update(['status' => 'completed', 'step' => null, 'completed_at' => now()]);

        if (! $wasComplete) {
            // The new tenant's credentials exist only in the control DB (docs/m9-spec.md area 1, schedule).
            app(BackupService::class)->controlAfterChange();
        }
    }

    /** Apply pending tenant migrations and re-grant the runtime role. Also used for upgrades. */
    public function migrate(Tenant $tenant): void
    {
        // Never beside a backup or restore of the same tenant.
        $this->lock->run($tenant->id, fn () => $this->applySchema($tenant->database()->firstOrFail()));
    }

    /**
     * Migrations, grants and permission catalog for one target database. A restore passes an unsaved copy of the
     * tenant's pointer, so the live database is not touched.
     */
    public function applySchema(TenantDatabase $database): void
    {
        $this->asAdmin($database, function (Connection $admin) use ($database) {
            $exit = Artisan::call('migrate', ['--database' => 'tenant_admin', '--path' => 'database/migrations/tenant', '--force' => true]);

            if ($exit !== 0) {
                throw new ProvisioningFailed(trim(Artisan::output()));
            }

            // The runtime role reads and writes rows; it can never change the schema.
            $role = $this->quote($database->username_encrypted);
            $admin->statement("GRANT USAGE ON SCHEMA public TO {$role}");
            $admin->statement("GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO {$role}");
            $admin->statement("GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO {$role}");
            $admin->statement("REVOKE INSERT, UPDATE, DELETE ON migrations FROM {$role}");
            foreach (self::APPEND_ONLY as $table) {
                $admin->statement("REVOKE UPDATE, DELETE ON {$table} FROM {$role}");
            }

            $this->permissions->sync($admin);
        });
    }

    /** Create the tenant's role. An existing role gets its stored password again unless $onlyIfMissing. */
    public function ensureRole(TenantDatabase $database, bool $onlyIfMissing = false): void
    {
        $db = DB::connection('provisioner');
        $role = $database->username_encrypted;
        $exists = (bool) $db->selectOne('SELECT 1 FROM pg_roles WHERE rolname = ?', [$role]);

        if ($exists && $onlyIfMissing) {
            return;
        }

        $db->unprepared(sprintf(
            '%s ROLE %s LOGIN NOCREATEDB NOCREATEROLE PASSWORD %s',
            $exists ? 'ALTER' : 'CREATE',
            $this->quote($role),
            $db->getPdo()->quote($database->password_encrypted),
        ));
    }

    /** Create the target database if missing, closed to everyone but the tenant's role (which must exist). */
    public function ensureDatabase(TenantDatabase $database): void
    {
        $db = DB::connection('provisioner');
        $name = $this->quote($database->database_name);

        if (! $db->selectOne('SELECT 1 FROM pg_database WHERE datname = ?', [$database->database_name])) {
            $db->unprepared("CREATE DATABASE {$name} ENCODING 'UTF8' TEMPLATE template0");
        }

        $db->unprepared("REVOKE ALL ON DATABASE {$name} FROM PUBLIC");
        $db->unprepared("GRANT CONNECT ON DATABASE {$name} TO ".$this->quote($database->username_encrypted));
    }

    private function runCreateRole(Tenant $tenant): void
    {
        $this->ensureRole($tenant->database()->firstOrFail());
    }

    private function runCreateDatabase(Tenant $tenant): void
    {
        $this->ensureDatabase($tenant->database()->firstOrFail());
    }

    private function runSubscribe(Tenant $tenant, ProvisioningJob $job): void
    {
        $this->subscriptions->subscribe($tenant, $job->plan_code);
    }

    private function runActivate(Tenant $tenant): void
    {
        if ($tenant->refresh()->status === TenantStatus::Provisioning) {
            $tenant->transitionTo(TenantStatus::Active, 'Provisioning completed');
        }
    }

    private function asAdmin(TenantDatabase $database, callable $callback): void
    {
        DB::purge('tenant_admin');
        config(['database.connections.tenant_admin' => array_merge(
            config('database.connections.control'),
            ['database' => $database->database_name, 'host' => $database->host, 'port' => $database->port],
        )]);

        try {
            $callback(DB::connection('tenant_admin'));
        } finally {
            DB::purge('tenant_admin');
        }
    }

    private function quote(string $identifier): string
    {
        return '"'.str_replace('"', '""', $identifier).'"';
    }
}
