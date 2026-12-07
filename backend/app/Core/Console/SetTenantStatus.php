<?php

namespace App\Core\Console;

use App\Core\Tenant\Tenant;
use App\Core\Tenant\TenantStatus;
use Illuminate\Console\Command;

class SetTenantStatus extends Command
{
    protected $signature = 'rms:tenant:status {slug} {status : active|suspended|cancelled} {--reason=}';

    protected $description = 'Suspend, reactivate or cancel a tenant';

    public function handle(): int
    {
        $status = TenantStatus::tryFrom($this->argument('status'));

        if (! $status) {
            $this->error('Unknown status.');

            return self::INVALID;
        }

        Tenant::where('slug', $this->argument('slug'))->firstOrFail()->transitionTo($status, $this->option('reason'));
        $this->info("Status is now {$status->value}.");

        return self::SUCCESS;
    }
}
