<?php

namespace App\Core\Console;

use App\Core\Tenant\Tenant;
use App\Core\Tenant\TenantManager;
use App\Core\Tenant\TenantStatus;
use App\Modules\Pos\Idempotency;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/** docs/m4-spec.md §2: idempotency keys live 24 hours. */
class PurgeIdempotencyKeys extends Command
{
    protected $signature = 'rms:idempotency:purge';

    protected $description = 'Delete idempotency keys older than 24 hours in every tenant';

    public function handle(TenantManager $tenants): int
    {
        $failed = 0;
        foreach (Tenant::query()->whereIn('status', [TenantStatus::Active, TenantStatus::Suspended])->get() as $tenant) {
            try {
                $n = $tenants->run($tenant, fn () => DB::connection('tenant')->table('idempotency_keys')
                    ->where('created_at', '<', now()->subHours(Idempotency::HOURS))->delete());
                $this->info("{$tenant->slug}: {$n} purged");
            } catch (Throwable $e) {
                $failed++;
                report($e);
                $this->error("{$tenant->slug}: {$e->getMessage()}");
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
