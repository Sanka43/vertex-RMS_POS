<?php

namespace App\Core\Console;

use App\Core\Tenant\TenantProvisioner;
use Illuminate\Console\Command;

class CreateTenant extends Command
{
    protected $signature = 'rms:tenant:create {name} {--slug=} {--plan=}';

    protected $description = 'Register a restaurant account and provision its database';

    public function handle(TenantProvisioner $provisioner): int
    {
        $tenant = $provisioner->register($this->argument('name'), $this->option('slug'), $this->option('plan'));
        $this->line("Registered {$tenant->slug} ({$tenant->tenant_code}).");
        $provisioner->provision($tenant);
        $this->info('Provisioned and active.');

        return self::SUCCESS;
    }
}
