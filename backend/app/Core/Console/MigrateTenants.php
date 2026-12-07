<?php

namespace App\Core\Console;

use App\Core\Tenant\Tenant;
use App\Core\Tenant\TenantProvisioner;
use App\Core\Tenant\TenantStatus;
use Illuminate\Console\Command;
use Throwable;

class MigrateTenants extends Command
{
    protected $signature = 'rms:tenant:migrate {slug? : one tenant; all if omitted}';

    protected $description = 'Apply pending tenant migrations, tenant by tenant';

    public function handle(TenantProvisioner $provisioner): int
    {
        $tenants = Tenant::query()
            ->whereIn('status', [TenantStatus::Active, TenantStatus::Suspended])
            ->when($this->argument('slug'), fn ($q, $slug) => $q->where('slug', $slug))
            ->get();
        $failed = 0;

        // One tenant failing must not stop the rest.
        foreach ($tenants as $tenant) {
            try {
                $provisioner->migrate($tenant);
                $this->info("{$tenant->slug}: ok");
            } catch (Throwable $e) {
                $failed++;
                report($e);
                $this->error("{$tenant->slug}: {$e->getMessage()}");
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
