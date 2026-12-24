<?php

namespace App\Core\Console;

use App\Core\Tenant\Tenant;
use App\Core\Tenant\TenantManager;
use App\Modules\Business\Branch;
use App\Modules\Business\Business;
use App\Modules\Inventory\DefaultUnits;
use App\Modules\Inventory\InventoryService;
use App\Modules\Pos\Money;
use App\Modules\Pos\PosService;
use App\Modules\Pos\TaxCalculator;
use App\Modules\Users\Role;
use App\Modules\Users\User;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Load-test data (docs/m9-spec.md §4): tenant `load` only, local/testing only.
 * Builds on rms:demo (2 branches, taxes, menu, floors), then adds cashiers, stock items and links, and N paid orders
 * over the last 365 business days with bills, taxes, payments, partial/full refunds, cancelled orders, line voids,
 * sale and sale_reversal movements. Totals come from the real TaxCalculator. Deterministic (fixed random seed).
 * Rows are bulk-inserted for speed, so no audit rows and no kitchen tickets are written for the history.
 * Issues one API token per cashier to load/.tokens.json (git-ignored); --cleanup deletes them.
 */
class LoadSeed extends Command
{
    protected $signature = 'rms:load:seed {--slug=load} {--orders=100000} {--cashiers=20} {--cleanup : delete the cashier tokens and the token file}';

    protected $description = 'Seed the load-test tenant with a year of orders and issue cashier tokens (local/testing, slug "load" only)';

    private const TOKEN_NAME = 'load-test';

    private const SEED = 9090;

    private Connection $db;

    /** @var array<string, list<array>> rows waiting for insert, by table */
    private array $buffer = [];

    public function handle(TenantManager $tenants, TaxCalculator $calculator): int
    {
        if (! app()->environment('local', 'testing')) {
            $this->error('rms:load:seed only runs in local or testing.');

            return self::FAILURE;
        }
        if ($this->option('slug') !== 'load') {
            $this->error('rms:load:seed only works on the tenant "load".');

            return self::FAILURE;
        }
        $tokenFile = base_path('../load/.tokens.json');

        if ($this->option('cleanup')) {
            $tenant = Tenant::query()->where('slug', 'load')->first();
            $n = $tenant ? $tenants->run($tenant, fn () => DB::connection('tenant')->table('personal_access_tokens')->where('name', self::TOKEN_NAME)->delete()) : 0;
            @unlink($tokenFile);
            $this->info("Deleted {$n} load-test token(s) and the token file.");

            return self::SUCCESS;
        }

        $orders = max(1, (int) $this->option('orders'));
        $cashiers = max(2, (int) $this->option('cashiers'));

        if (Artisan::call('rms:demo', ['--slug' => 'load', '--name' => 'Load Test']) !== 0) {
            $this->error(trim(Artisan::output()));

            return self::FAILURE;
        }
        $tenant = Tenant::query()->where('slug', 'load')->firstOrFail();

        $existing = $tenants->run($tenant, fn () => DB::connection('tenant')->table('orders')->count());
        if ($existing > 0) {
            $this->warn("Tenant load already has {$existing} orders; history not reseeded (drop the load tenant database to rebuild).");
        }

        $started = microtime(true);
        $tokens = $tenants->run($tenant, function () use ($calculator, $orders, $cashiers, $existing) {
            $this->db = DB::connection('tenant');
            $setup = $this->db->transaction(fn () => $this->setup($cashiers));
            if ($existing === 0) {
                mt_srand(self::SEED);
                $this->db->transaction(fn () => $this->history($calculator, $setup, $orders));
            }

            return $this->issueTokens($setup);
        });

        if (! is_dir(dirname($tokenFile))) {
            mkdir(dirname($tokenFile), 0700, true);
        }
        file_put_contents($tokenFile, json_encode(['tenant' => 'load', 'cashiers' => $tokens], JSON_PRETTY_PRINT));

        $this->analyze($tenant);
        $this->info(sprintf('Done in %.0f s. %d cashier tokens written to load/.tokens.json.', microtime(true) - $started, count($tokens)));

        return self::SUCCESS;
    }

    /** Cashiers, service charge on every item, one stock item per menu item, opening stock. Idempotent. */
    private function setup(int $cashiers): array
    {
        $business = Business::query()->orderBy('created_at')->firstOrFail();
        $branches = Branch::query()->where('business_id', $business->id)->orderBy('created_at')->get()->values();
        $now = now();
        $roleId = Role::query()->where('name', 'Cashier')->value('id');

        $users = [];
        for ($i = 1; $i <= $cashiers; $i++) {
            $branch = $branches[($i - 1) % $branches->count()];
            $email = sprintf('load.cashier%02d@load.test', $i);
            $user = User::query()->where('email', $email)->first();
            if (! $user) {
                $user = User::create(['name' => sprintf('Load Cashier %02d', $i), 'email' => $email,
                    'password_hash' => Str::random(40), 'status' => 'active']);
                $user->assignments()->create(['role_id' => $roleId, 'business_id' => $business->id, 'branch_id' => $branch->id]);
            }
            $users[$branch->id][] = $user;
        }

        DefaultUnits::seed($business->id);
        DefaultUnits::seedConversions($business->id);
        $pcs = $this->db->table('units_of_measure')->where('business_id', $business->id)->where('abbreviation', 'pcs')->value('id');
        $items = $this->db->table('menu_items')->where('business_id', $business->id)->orderBy('sku')->get(['id', 'sku', 'name']);
        $stockOf = [];
        foreach ($items as $item) {
            $stockId = $this->db->table('inventory_items')->where('business_id', $business->id)->where('item_code', $item->sku)->value('id');
            if (! $stockId) {
                $stockId = (string) Str::uuid7();
                $this->db->table('inventory_items')->insert(['id' => $stockId, 'business_id' => $business->id, 'item_code' => $item->sku,
                    'name' => "{$item->name} (portion)", 'base_unit_id' => $pcs, 'minimum_stock' => 50, 'created_at' => $now, 'updated_at' => $now]);
                $this->db->table('menu_item_stock_links')->insert(['menu_item_id' => $item->id, 'inventory_item_id' => $stockId,
                    'business_id' => $business->id, 'quantity_per_sale' => 1, 'created_at' => $now, 'updated_at' => $now]);
            }
            $stockOf[$item->id] = $stockId;
        }

        $profiles = [];
        $tables = [];
        foreach ($branches as $branch) {
            $sc = $this->db->table('branch_tax_profiles')->where('branch_id', $branch->id)->where('tax_type', 'service_charge')->value('id');
            foreach ($items as $item) {
                if ($sc) {
                    $this->db->table('menu_item_tax_profiles')->insertOrIgnore(['branch_id' => $branch->id, 'menu_item_id' => $item->id, 'tax_profile_id' => $sc]);
                }
            }
            $profiles[$branch->id] = $this->db->table('branch_tax_profiles')->where('branch_id', $branch->id)->where('is_active', true)->get()
                ->map(fn ($p) => (object) ['id' => $p->id, 'tax_name' => $p->tax_name, 'tax_type' => $p->tax_type, 'rate' => $p->rate, 'is_inclusive' => (bool) $p->is_inclusive])
                ->keyBy('id')->all();
            $tables[$branch->id] = $this->db->table('dining_tables')->where('branch_id', $branch->id)->whereNull('archived_at')->pluck('id')->all();
        }

        // Sellable variants with the branch price and the item's tax links.
        $links = $this->db->table('menu_item_tax_profiles')->get()->groupBy(fn ($r) => $r->branch_id.'|'.$r->menu_item_id);
        $variants = [];
        foreach ($branches as $branch) {
            $rows = $this->db->table('item_variants as v')->join('menu_items as i', 'i.id', '=', 'v.menu_item_id')
                ->leftJoin('branch_menu_prices as p', fn ($j) => $j->on('p.item_variant_id', '=', 'v.id')->where('p.branch_id', $branch->id))
                ->where('i.business_id', $business->id)->whereRaw('COALESCE(p.is_available, true)')
                ->orderBy('i.sku')->orderBy('v.sort_order')
                ->get(['v.id', 'v.name as variant', 'i.id as item_id', 'i.name as item', 'i.sku', DB::raw('COALESCE(p.price, v.base_price) as price')]);
            foreach ($rows as $r) {
                $r->tax_ids = ($links[$branch->id.'|'.$r->item_id] ?? collect())->pluck('tax_profile_id')->values()->all();
                $variants[$branch->id][] = $r;
            }
        }

        $locations = $branches->mapWithKeys(fn ($br) => [$br->id => InventoryService::defaultLocationId($business->id, $br->id)])->all();

        return compact('business', 'branches', 'locations', 'users', 'stockOf', 'profiles', 'tables', 'variants');
    }

    private function history(TaxCalculator $calculator, array $s, int $total): void
    {
        $business = $s['business'];
        $branches = $s['branches'];
        $tz = $branches[0]->timezone ?: config('rms.default_timezone');
        $today = CarbonImmutable::now($tz)->startOfDay();
        $days = 365;
        $slots = $days * $branches->count();
        $sold = []; // [branch][stock item] => qty

        $done = 0;
        $bar = $this->output->createProgressBar($total);
        for ($d = $days; $d >= 1; $d--) {
            $date = $today->subDays($d);
            foreach ($branches as $bi => $branch) {
                $slot = ($days - $d) * $branches->count() + $bi;
                $count = intdiv($total, $slots) + ($slot < $total % $slots ? 1 : 0);
                $seq = 0;
                $bills = 0;
                for ($n = 0; $n < $count; $n++) {
                    $seq++;
                    $this->order($calculator, $s, $branch, $date, $seq, $bills, $sold);
                    $done++;
                }
                if ($seq > 0) {
                    $this->push('branch_order_sequences', ['branch_id' => $branch->id, 'business_date' => $date->toDateString(),
                        'last_order_number' => $seq, 'last_bill_number' => $bills, 'last_ticket_number' => 0]);
                }
            }
            $this->flush();
            $bar->setProgress($done);
        }
        $bar->finish();
        $this->newLine();

        // Opening stock a year ago, then balances = sum of movements.
        $opening = $today->subDays($days + 1)->setTime(8, 0);
        $userId = $s['users'][$branches[0]->id][0]->id;
        foreach ($branches as $branch) {
            foreach (array_unique($s['stockOf']) as $stockId) {
                $this->push('stock_movements', ['id' => (string) Str::uuid7(), 'business_id' => $business->id, 'inventory_item_id' => $stockId,
                    'branch_id' => $branch->id, 'location_id' => $s['locations'][$branch->id], 'movement_type' => 'opening', 'quantity' => '1000000.000', 'reference_type' => null,
                    'reference_id' => null, 'reason' => 'Load test opening stock', 'created_by' => $userId, 'created_at' => $opening]);
            }
        }
        $this->flush();
        $this->db->statement('INSERT INTO stock_balances (inventory_item_id, location_id, branch_id, business_id, quantity_on_hand, updated_at)
            SELECT inventory_item_id, location_id, branch_id, business_id, sum(quantity), now() FROM stock_movements GROUP BY 1, 2, 3, 4
            ON CONFLICT (inventory_item_id, location_id) DO UPDATE SET quantity_on_hand = EXCLUDED.quantity_on_hand, updated_at = now()');
    }

    private function order(TaxCalculator $calculator, array $s, Branch $branch, CarbonImmutable $date, int $seq, int &$bills, array &$sold): void
    {
        $business = $s['business'];
        $cashier = $s['users'][$branch->id][mt_rand(0, count($s['users'][$branch->id]) - 1)]->id;
        $opened = $date->setTime(10, 0)->addSeconds(mt_rand(0, 12 * 3600 - 1600));
        $dineIn = $s['tables'][$branch->id] !== [] && mt_rand(1, 100) <= 30;
        $roll = mt_rand(1, 1000);
        $kind = match (true) {
            $roll <= 20 => 'cancelled', $roll <= 40 => 'refunded', $roll <= 80 => 'partial', default => 'paid'
        };
        $discount = $kind !== 'cancelled' && mt_rand(1, 100) <= 5 ? ['type' => 'percent', 'value' => '10'] : ['type' => null, 'value' => null];

        $orderId = (string) Str::uuid7();
        $order = [
            'id' => $orderId, 'business_id' => $business->id, 'branch_id' => $branch->id,
            'order_number' => PosService::formatNumber($date->toDateString(), $seq), 'business_date' => $date->toDateString(),
            'order_type' => $dineIn ? 'dine_in' : 'takeaway', 'table_id' => $dineIn ? $s['tables'][$branch->id][mt_rand(0, count($s['tables'][$branch->id]) - 1)] : null,
            'customer_name' => null, 'customer_phone' => null, 'guest_count' => $dineIn ? mt_rand(1, 6) : null,
            'discount_type' => $discount['type'], 'discount_value' => $discount['value'], 'discount_reason' => $discount['type'] ? 'Load test regular' : null,
            'note' => null, 'currency_code' => 'LKR', 'opened_by' => $cashier, 'opened_at' => $opened, 'created_at' => $opened,
            'closed_by' => null, 'closed_at' => null, 'cancelled_by' => null, 'cancelled_at' => null, 'cancel_reason' => null,
            'subtotal' => '0.00', 'discount_total' => '0.00', 'service_charge_total' => '0.00', 'tax_total' => '0.00', 'grand_total' => '0.00',
            'paid_total' => '0.00', 'refunded_total' => '0.00', 'version' => 1,
        ];

        // 1–3 distinct variants, quantity 1–3; 3% of orders also carry a voided line.
        $pool = $s['variants'][$branch->id];
        $picked = [];
        $want = $kind === 'partial' ? mt_rand(2, 3) : mt_rand(1, 3);
        while (count($picked) < $want) {
            $picked[mt_rand(0, count($pool) - 1)] = true;
        }
        $lines = [];
        $calc = [];
        foreach (array_keys($picked) as $k) {
            $v = $pool[$k];
            $qty = mt_rand(1, 3);
            $id = (string) Str::uuid7();
            $sub = Money::of($v->price)->multipliedBy($qty);
            $lines[$id] = ['id' => $id, 'order_id' => $orderId, 'menu_item_id' => $v->item_id, 'item_variant_id' => $v->id,
                'item_name' => $v->item, 'variant_name' => $v->variant, 'sku' => $v->sku, 'quantity' => $qty, 'unit_price' => Money::str($v->price),
                'modifiers_total' => '0.00', 'line_subtotal' => (string) $sub, 'tax_profile_ids' => json_encode($v->tax_ids),
                'kitchen_status' => $kind === 'cancelled' ? 'cancelled' : 'served', 'voided_at' => null, 'voided_by' => null, 'void_reason' => null,
                'added_by' => $cashier, 'created_at' => $opened, 'updated_at' => $opened];
            $calc[$id] = ['gross' => $sub, 'line_discount' => '0', 'tax_profile_ids' => $v->tax_ids];
        }
        if ($kind !== 'cancelled' && mt_rand(1, 100) <= 3) {
            $v = $pool[mt_rand(0, count($pool) - 1)];
            $id = (string) Str::uuid7();
            $lines[$id] = ['id' => $id, 'order_id' => $orderId, 'menu_item_id' => $v->item_id, 'item_variant_id' => $v->id,
                'item_name' => $v->item, 'variant_name' => $v->variant, 'sku' => $v->sku, 'quantity' => 1, 'unit_price' => Money::str($v->price),
                'modifiers_total' => '0.00', 'line_subtotal' => Money::str($v->price), 'tax_profile_ids' => json_encode($v->tax_ids),
                'kitchen_status' => 'cancelled', 'voided_at' => $opened->addMinutes(2), 'voided_by' => $cashier, 'void_reason' => 'Customer changed mind',
                'added_by' => $cashier, 'created_at' => $opened, 'updated_at' => $opened->addMinutes(2)];
        }

        $r = $calculator->calculate($calc, $s['profiles'][$branch->id], $order['order_type'], $discount);
        foreach (['subtotal', 'discount_total', 'service_charge_total', 'tax_total', 'grand_total'] as $c) {
            $order[$c] = (string) $r['totals'][$c];
        }
        $history = fn (?string $from, string $to, $at, ?string $reason = null) => $this->push('order_status_history', ['id' => (string) Str::uuid7(),
            'order_id' => $orderId, 'from_status' => $from, 'to_status' => $to, 'reason' => $reason, 'changed_by' => $cashier, 'changed_at' => $at]);
        $history(null, 'open', $opened);

        if ($kind === 'cancelled') {
            $at = $opened->addMinutes(5);
            $order = ['status' => 'cancelled', 'cancelled_by' => $cashier, 'cancelled_at' => $at, 'cancel_reason' => 'Customer left', 'version' => 2, 'updated_at' => $at] + $order;
            $history('open', 'cancelled', $at, 'Customer left');
            $this->push('orders', $order);
            foreach ($lines as $l) {
                $this->push('order_lines', $l);
            }

            return;
        }

        $billAt = $opened->addMinutes(mt_rand(15, 50));
        $paidAt = $billAt->addMinutes(mt_rand(1, 5));
        $grand = $r['totals']['grand_total'];
        $billId = (string) Str::uuid7();
        $bills++;
        $this->push('bills', ['id' => $billId, 'business_id' => $business->id, 'branch_id' => $branch->id, 'order_id' => $orderId,
            'bill_number' => PosService::formatNumber($date->toDateString(), $bills, 'B'), 'status' => 'paid',
            'subtotal' => (string) $r['totals']['subtotal'], 'discount_total' => (string) $r['totals']['discount_total'],
            'service_charge_total' => (string) $r['totals']['service_charge_total'], 'tax_total' => (string) $r['totals']['tax_total'],
            'tax_inclusive_total' => (string) $r['totals']['tax_inclusive_total'], 'grand_total' => (string) $grand,
            'paid_total' => (string) $grand, 'balance_due' => '0.00', 'print_count' => 1, 'issued_by' => $cashier, 'issued_at' => $billAt,
            'voided_by' => null, 'voided_at' => null, 'void_reason' => null, 'created_at' => $billAt, 'updated_at' => $paidAt]);
        $billLines = [];
        foreach ($r['lines'] as $lineId => $x) {
            $l = $lines[$lineId];
            $blId = (string) Str::uuid7();
            $billLines[$lineId] = ['id' => $blId, 'total' => Money::round($x['total'])];
            $this->push('bill_lines', ['id' => $blId, 'bill_id' => $billId, 'order_line_id' => $lineId,
                'description' => "{$l['item_name']} ({$l['variant_name']})", 'quantity' => $l['quantity'], 'unit_price' => $l['unit_price'],
                'discount_amount' => (string) Money::round($x['discount']), 'net_amount' => (string) Money::round($x['net']),
                'service_charge_amount' => (string) Money::round($x['sc']), 'tax_amount' => (string) Money::round($x['tax']),
                'total_amount' => (string) Money::round($x['total']), 'created_at' => $billAt]);
        }
        foreach ($r['taxes'] as $t) {
            $this->push('bill_taxes', ['id' => (string) Str::uuid7(), 'bill_id' => $billId, 'tax_profile_id' => $t['tax_profile_id'],
                'tax_name' => $t['tax_name'], 'tax_type' => $t['tax_type'], 'rate' => (string) $t['rate'], 'is_inclusive' => $t['is_inclusive'],
                'taxable_amount' => (string) $t['taxable_amount'], 'tax_amount' => (string) Money::round($t['tax_amount']), 'created_at' => $billAt]);
        }

        $cash = mt_rand(1, 100) <= 65;
        $tendered = $cash ? BigDecimal::of((string) (intdiv((int) ceil((float) (string) $grand), 1000) + 1) * 1000)->toScale(2) : null;
        $this->push('payments', ['id' => (string) Str::uuid7(), 'business_id' => $business->id, 'branch_id' => $branch->id, 'order_id' => $orderId,
            'bill_id' => $billId, 'method' => $cash ? 'cash' : 'card', 'amount' => (string) $grand,
            'tendered' => $tendered ? (string) $tendered : null, 'change_due' => $tendered ? (string) $tendered->minus($grand) : null,
            'reference' => $cash ? null : sprintf('LOAD%06d', mt_rand(0, 999999)), 'status' => 'completed', 'received_by' => $cashier,
            'received_at' => $paidAt, 'voided_by' => null, 'voided_at' => null, 'void_reason' => null, 'created_at' => $paidAt, 'updated_at' => $paidAt]);
        $history('open', 'billed', $billAt);
        $history('billed', 'paid', $paidAt);

        // Stock: one sale movement per order and stock item, billed lines only.
        $this->push('inventory_sale_applications', ['order_id' => $orderId, 'branch_id' => $branch->id, 'applied_at' => $paidAt,
            'reversed_at' => $kind === 'refunded' ? $paidAt->addHour() : null]);
        $perItem = [];
        foreach ($billLines as $lineId => $_) {
            $stock = $s['stockOf'][$lines[$lineId]['menu_item_id']];
            $perItem[$stock] = ($perItem[$stock] ?? 0) + $lines[$lineId]['quantity'];
        }
        foreach ($perItem as $stock => $q) {
            $this->push('stock_movements', ['id' => (string) Str::uuid7(), 'business_id' => $business->id, 'inventory_item_id' => $stock,
                'branch_id' => $branch->id, 'location_id' => $s['locations'][$branch->id], 'movement_type' => 'sale', 'quantity' => (string) -$q, 'reference_type' => 'order',
                'reference_id' => $orderId, 'reason' => null, 'created_by' => $cashier, 'created_at' => $paidAt]);
        }

        $status = 'paid';
        $refunded = BigDecimal::zero()->toScale(2);
        $closedAt = $paidAt;
        if ($kind !== 'paid') {
            $refundAt = $paidAt->addHour();
            $refundId = (string) Str::uuid7();
            $take = $kind === 'refunded' ? array_keys($billLines) : [array_key_first($billLines)];
            $back = [];
            foreach ($take as $lineId) {
                $refunded = $refunded->plus($billLines[$lineId]['total']);
                $stock = $s['stockOf'][$lines[$lineId]['menu_item_id']];
                $back[$stock] = ($back[$stock] ?? 0) + $lines[$lineId]['quantity'];
            }
            if ($refunded->isGreaterThan(0)) {
                $this->push('refunds', ['id' => $refundId, 'business_id' => $business->id, 'branch_id' => $branch->id, 'order_id' => $orderId,
                    'bill_id' => $billId, 'amount' => (string) $refunded, 'method' => $cash ? 'cash' : 'card',
                    'reference' => $cash ? null : sprintf('RLOAD%06d', mt_rand(0, 999999)), 'reason' => 'Load test complaint',
                    'refunded_by' => $cashier, 'refunded_at' => $refundAt, 'created_at' => $refundAt]);
                foreach ($take as $lineId) {
                    $this->push('refund_lines', ['id' => (string) Str::uuid7(), 'refund_id' => $refundId, 'bill_id' => $billId,
                        'bill_line_id' => $billLines[$lineId]['id'], 'quantity' => $lines[$lineId]['quantity'],
                        'amount' => (string) $billLines[$lineId]['total'], 'created_at' => $refundAt]);
                }
                foreach ($back as $stock => $q) {
                    $this->push('stock_movements', ['id' => (string) Str::uuid7(), 'business_id' => $business->id, 'inventory_item_id' => $stock,
                        'branch_id' => $branch->id, 'location_id' => $s['locations'][$branch->id], 'movement_type' => 'sale_reversal', 'quantity' => (string) $q, 'reference_type' => 'refund',
                        'reference_id' => $refundId, 'reason' => 'Load test complaint', 'created_by' => $cashier, 'created_at' => $refundAt]);
                }
                $status = $refunded->isEqualTo($grand) ? 'refunded' : 'partially_refunded';
                $history('paid', $status, $refundAt, 'Load test complaint');
                $closedAt = $refundAt;
            }
        }

        $this->push('orders', ['status' => $status, 'paid_total' => (string) $grand, 'refunded_total' => (string) $refunded,
            'closed_by' => $cashier, 'closed_at' => $paidAt, 'version' => $status === 'paid' ? 3 : 4, 'updated_at' => $closedAt] + $order);
        foreach ($lines as $l) {
            $this->push('order_lines', $l);
        }
    }

    private function push(string $table, array $row): void
    {
        $this->buffer[$table][] = $row;
    }

    /** Insert in FK order, 1,000 rows at a time. */
    private function flush(): void
    {
        foreach (['orders', 'order_lines', 'order_status_history', 'bills', 'bill_lines', 'bill_taxes', 'payments', 'refunds', 'refund_lines',
            'inventory_sale_applications', 'stock_movements', 'branch_order_sequences'] as $table) {
            foreach (array_chunk($this->buffer[$table] ?? [], 1000) as $chunk) {
                $this->db->table($table)->insert($chunk);
            }
            unset($this->buffer[$table]);
        }
    }

    /** One token per cashier; old load-test tokens are replaced. Returns [{email, branch_id, token}]. */
    private function issueTokens(array $s): array
    {
        $out = [];
        foreach ($s['users'] as $branchId => $users) {
            foreach ($users as $user) {
                $user->tokens()->where('name', self::TOKEN_NAME)->delete();
                $out[] = ['email' => $user->email, 'branch_id' => $branchId, 'token' => $user->createToken(self::TOKEN_NAME)->plainTextToken];
            }
        }

        return $out;
    }

    /** ANALYZE as the database owner (the tenant role cannot). */
    private function analyze(Tenant $tenant): void
    {
        $database = DB::connection('control')->table('tenant_database_connections')
            ->where('tenant_id', $tenant->id)->value('database_name');
        config(['database.connections.load_admin' => array_merge(config('database.connections.control'), ['database' => $database])]);
        DB::purge('load_admin');
        DB::connection('load_admin')->statement('ANALYZE');
        DB::purge('load_admin');
    }
}
