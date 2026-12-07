<?php

namespace App\Core\Console;

use App\Core\Tenant\Tenant;
use App\Core\Tenant\TenantProvisioner;
use Illuminate\Console\Command;

class ProvisionTenant extends Command
{
    protected $signature = 'rms:tenant:provision {slug}';

    protected $description = 'Resume provisioning that failed part way';

    public function handle(TenantProvisioner $provisioner): int
    {
        $provisioner->provision(Tenant::where('slug', $this->argument('slug'))->firstOrFail());
        $this->info('Provisioned.');

        return self::SUCCESS;
    }
}
