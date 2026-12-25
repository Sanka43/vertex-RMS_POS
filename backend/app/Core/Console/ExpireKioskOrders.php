<?php

namespace App\Core\Console;

use App\Core\Tenant\Tenant;
use App\Core\Tenant\TenantManager;
use App\Core\Tenant\TenantStatus;
use App\Modules\Kiosk\KioskService;
use Illuminate\Console\Command;
use Throwable;

/** docs/m13-spec.md §c decision 4: unpaid kiosk orders past the branch timeout are cancelled, in every tenant. */
class ExpireKioskOrders extends Command
{
    protected $signature = 'rms:kiosk:expire';

    protected $description = 'Cancel unpaid kiosk orders older than the branch timeout in every tenant';

    public function handle(TenantManager $tenants): int
    {
        $failed = 0;
        foreach (Tenant::query()->where('status', TenantStatus::Active)->get() as $tenant) {
            try {
                $n = $tenants->run($tenant, fn () => app(KioskService::class)->cancelUnpaid());
                $this->info("{$tenant->slug}: {$n} cancelled");
            } catch (Throwable $e) {
                $failed++;
                report($e);
                $this->error("{$tenant->slug}: {$e->getMessage()}");
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
