<?php

namespace App\Core\Console;

use App\Core\Tenant\Tenant;
use App\Core\Tenant\TenantManager;
use App\Core\Tenant\TenantStatus;
use App\Modules\Qr\QrService;
use Illuminate\Console\Command;
use Throwable;

/** docs/m10b-ui.md §6: QR lines nobody approved within 30 minutes expire, in every tenant. */
class ExpireQrLines extends Command
{
    protected $signature = 'rms:qr:expire';

    protected $description = 'Expire pending QR order lines older than 30 minutes in every tenant';

    public function handle(TenantManager $tenants): int
    {
        $failed = 0;
        foreach (Tenant::query()->where('status', TenantStatus::Active)->get() as $tenant) {
            try {
                $n = $tenants->run($tenant, fn () => QrService::expirePending());
                $this->info("{$tenant->slug}: {$n} expired");
            } catch (Throwable $e) {
                $failed++;
                report($e);
                $this->error("{$tenant->slug}: {$e->getMessage()}");
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
