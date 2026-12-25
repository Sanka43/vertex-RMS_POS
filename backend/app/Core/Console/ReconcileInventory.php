<?php

namespace App\Core\Console;

use App\Core\Tenant\Tenant;
use App\Core\Tenant\TenantManager;
use App\Modules\Inventory\InventoryService;
use App\Modules\Pos\Order;
use Illuminate\Console\Command;

/** docs/m7-spec.md: re-apply stock deduction for paid orders whose deduction failed (no inventory_sale_applications row). */
class ReconcileInventory extends Command
{
    protected $signature = 'rms:inventory:reconcile {slug}';

    protected $description = 'Deduct stock for paid orders that have no stock deduction yet';

    public function handle(TenantManager $tenants, InventoryService $inventory): int
    {
        $tenant = Tenant::query()->where('slug', $this->argument('slug'))->firstOrFail();
        $n = $tenants->run($tenant, function () use ($inventory) {
            $n = 0;
            Order::query()->whereIn('status', ['paid', 'partially_refunded', 'refunded'])
                ->whereNotExists(fn ($q) => $q->from('inventory_sale_applications as a')->whereColumn('a.order_id', 'orders.id'))
                ->lazyById()->each(function (Order $order) use ($inventory, &$n) {
                    if (($by = $order->closed_by ?? $order->opened_by) === null) {
                        return; // a customer-placed order nobody closed has no user to record the movement against
                    }
                    InventoryService::db()->transaction(function () use ($inventory, $order, $by, &$n) {
                        $n += $inventory->deductForOrder($order, $by) ? 1 : 0;
                    });
                });

            return $n;
        });
        $this->info("{$tenant->slug}: {$n} orders deducted");

        return self::SUCCESS;
    }
}
