<?php

namespace App\Core\Tenant;

use Closure;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Owns the `tenant` database connection. Nothing else may configure it. */
class TenantManager
{
    private ?Tenant $current = null;

    public function current(): ?Tenant
    {
        return $this->current;
    }

    public function connect(Tenant $tenant): void
    {
        $database = $tenant->database()->first()
            ?? throw new RuntimeException("Tenant {$tenant->tenant_code} has no database.");

        $this->disconnect();
        config(['database.connections.tenant' => array_merge(
            config('database.connections.control'),
            $database->connectionConfig(),
        )]);
        $this->current = $tenant;
    }

    public function disconnect(): void
    {
        DB::purge('tenant');
        config([
            'database.connections.tenant.database' => null,
            'database.connections.tenant.username' => null,
            'database.connections.tenant.password' => null,
        ]);
        $this->current = null;
    }

    /** Run a callback against one tenant, then restore whatever was connected before. */
    public function run(Tenant $tenant, Closure $callback): mixed
    {
        $previous = $this->current;
        $this->connect($tenant);

        try {
            return $callback($tenant);
        } finally {
            $previous ? $this->connect($previous) : $this->disconnect();
        }
    }
}
