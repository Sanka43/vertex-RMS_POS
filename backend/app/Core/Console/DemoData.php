<?php

namespace App\Core\Console;

use App\Core\Tenant\OwnerSetup;
use App\Core\Tenant\Tenant;
use App\Core\Tenant\TenantManager;
use App\Core\Tenant\TenantProvisioner;
use App\Modules\Business\Branch;
use App\Modules\Business\Business;
use App\Modules\Users\Role;
use App\Modules\Users\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Local-only demo tenant: owner, two branches, LKR taxes, a manager and staff. */
class DemoData extends Command
{
    protected $signature = 'rms:demo {--slug=demo} {--name=Demo Restaurant}';

    protected $description = 'Create or fill a demo tenant with sample data (local only)';

    public function handle(TenantProvisioner $provisioner, TenantManager $tenants, OwnerSetup $owners): int
    {
        if (! app()->environment('local', 'testing')) {
            $this->error('rms:demo only runs in local or testing.');

            return self::FAILURE;
        }

        $password = (string) config('rms.demo_password');

        if (strlen($password) < 10) {
            $this->error('Set DEMO_PASSWORD (min 10 characters) in .env.');

            return self::FAILURE;
        }

        $slug = $this->option('slug');
        $tenant = Tenant::query()->where('slug', $slug)->first()
            ?? $provisioner->register($this->option('name'), $slug);
        $provisioner->provision($tenant);
        $provisioner->migrate($tenant->refresh());

        $ownerEmail = "owner@{$slug}.test";
        $exists = $tenants->run($tenant, fn () => User::query()->where('email', $ownerEmail)->exists());

        if ($exists) {
            $menu = $tenants->run($tenant, fn () => $this->seedMenu());
            $this->info($menu ? "Added the demo menu and floors to {$slug}." : "Demo data already present in {$slug}.");

            return self::SUCCESS;
        }

        $owners->run($tenant, 'Demo Owner', $ownerEmail, $password);

        $tenants->run($tenant, fn () => DB::connection('tenant')->transaction(function () use ($slug, $password) {
            $business = Business::query()->orderBy('created_at')->firstOrFail();
            $main = Branch::query()->where('business_id', $business->id)->where('branch_code', 'MAIN')->firstOrFail();
            $main->update(['name' => 'Colombo 03', 'address' => 'Galle Road, Colombo 03', 'phone' => '+94112000001']);
            $kandy = Branch::create([
                'business_id' => $business->id, 'branch_code' => 'KANDY', 'name' => 'Kandy',
                'address' => 'Peradeniya Road, Kandy', 'phone' => '+94812000002',
                'timezone' => $business->timezone, 'currency' => $business->base_currency,
            ]);

            // Sample rates only; confirm with an accountant before M4.
            foreach ([$main, $kandy] as $branch) {
                $branch->taxProfiles()->createMany([
                    ['tax_name' => 'VAT', 'rate' => 18, 'tax_type' => 'tax', 'is_inclusive' => false],
                    ['tax_name' => 'Service charge', 'rate' => 10, 'tax_type' => 'service_charge', 'is_inclusive' => false],
                ]);
            }

            $roles = Role::query()->pluck('id', 'name');
            $staff = [
                ['Kamal Perera', "manager@{$slug}.test", 'Manager', $main],
                ['Nimali Silva', "cashier@{$slug}.test", 'Cashier', $main],
                ['Ruwan Fernando', "kitchen@{$slug}.test", 'Kitchen', $main],
                ['Dilini Jayasuriya', "kandy.manager@{$slug}.test", 'Manager', $kandy],
            ];

            foreach ($staff as [$name, $email, $role, $branch]) {
                $user = User::create(['name' => $name, 'email' => $email, 'password_hash' => $password, 'status' => 'active']);
                $user->assignments()->create(['role_id' => $roles[$role], 'business_id' => $branch->business_id, 'branch_id' => $branch->id]);
            }
        }));
        $tenants->run($tenant, fn () => $this->seedMenu());

        $this->info("Demo tenant {$slug} ready. Users: owner|manager|cashier|kitchen|kandy.manager@{$slug}.test, password from DEMO_PASSWORD.");

        return self::SUCCESS;
    }

    /** M3 sample menu, Colombo price overrides and floors. Skipped when the business already has a menu. */
    private function seedMenu(): bool
    {
        $db = DB::connection('tenant');

        return $db->transaction(function () use ($db) {
            $business = Business::query()->orderBy('created_at')->firstOrFail();

            if ($db->table('menu_categories')->where('business_id', $business->id)->exists()) {
                return false;
            }

            $now = now();
            $row = fn (array $data) => ['id' => (string) Str::uuid7(), 'created_at' => $now, 'updated_at' => $now] + $data;

            $spice = $row(['business_id' => $business->id, 'name' => 'Spice level', 'min_select' => 1, 'max_select' => 1]);
            $extras = $row(['business_id' => $business->id, 'name' => 'Extras', 'min_select' => 0, 'max_select' => 2]);
            $db->table('modifier_groups')->insert([$spice, $extras]);
            $db->table('modifier_options')->insert([
                $row(['modifier_group_id' => $spice['id'], 'name' => 'Mild', 'price_delta' => 0, 'sort_order' => 0]),
                $row(['modifier_group_id' => $spice['id'], 'name' => 'Medium', 'price_delta' => 0, 'sort_order' => 1]),
                $row(['modifier_group_id' => $spice['id'], 'name' => 'Hot', 'price_delta' => 0, 'sort_order' => 2]),
                $row(['modifier_group_id' => $extras['id'], 'name' => 'Extra egg', 'price_delta' => 150, 'sort_order' => 0]),
                $row(['modifier_group_id' => $extras['id'], 'name' => 'Extra cheese', 'price_delta' => 250, 'sort_order' => 1]),
            ]);

            // category => [[name, sku, type, kitchen, [variant => price], modifier groups]]
            $menu = [
                'Kottu' => [
                    ['Chicken Kottu', 'KOT-CHK', 'food', true, ['Regular' => 1250, 'Large' => 1650], [$spice, $extras]],
                    ['Cheese Kottu', 'KOT-CHS', 'food', true, ['Regular' => 1450, 'Large' => 1850], [$spice]],
                ],
                'Rice & Curry' => [
                    ['Chicken Rice & Curry', 'RC-CHK', 'food', true, ['Regular' => 950], [$spice]],
                    ['Vegetable Rice & Curry', 'RC-VEG', 'food', true, ['Regular' => 750], [$spice]],
                ],
                'Beverages' => [
                    ['Ceylon Tea', 'BEV-TEA', 'beverage', false, ['Regular' => 250], []],
                    ['Fresh Lime Juice', 'BEV-LIME', 'beverage', true, ['Regular' => 450, 'Large' => 600], []],
                ],
            ];

            $sort = 0;
            $variants = [];
            foreach ($menu as $categoryName => $items) {
                $category = $row(['business_id' => $business->id, 'name' => $categoryName, 'sort_order' => $sort++ * 10]);
                $db->table('menu_categories')->insert($category);

                foreach ($items as $i => [$name, $sku, $type, $kitchen, $prices, $groups]) {
                    $item = $row(['business_id' => $business->id, 'category_id' => $category['id'], 'name' => $name,
                        'sku' => $sku, 'item_type' => $type, 'is_kitchen_item' => $kitchen, 'sort_order' => $i]);
                    $db->table('menu_items')->insert($item);

                    $v = 0;
                    foreach ($prices as $variantName => $price) {
                        $variant = $row(['menu_item_id' => $item['id'], 'name' => $variantName, 'base_price' => $price, 'sort_order' => $v++]);
                        $db->table('item_variants')->insert($variant);
                        $variants[$sku][$variantName] = $variant['id'];
                    }
                    foreach ($groups as $g => $group) {
                        $db->table('menu_item_modifier_groups')->insert(['menu_item_id' => $item['id'],
                            'modifier_group_id' => $group['id'], 'business_id' => $business->id, 'sort_order' => $g]);
                    }
                }
            }

            $branches = Branch::query()->where('business_id', $business->id)->orderBy('created_at')->get();

            foreach ($branches as $branch) {
                // VAT on every item at every branch (sample only, like the rates).
                $vat = $branch->taxProfiles()->where('tax_name', 'VAT')->value('id');
                if ($vat) {
                    foreach ($db->table('menu_items')->where('business_id', $business->id)->pluck('id') as $itemId) {
                        $db->table('menu_item_tax_profiles')->insert(['branch_id' => $branch->id, 'menu_item_id' => $itemId, 'tax_profile_id' => $vat]);
                    }
                }
            }

            $main = $branches->firstWhere('branch_code', 'MAIN');
            $kandy = $branches->firstWhere('branch_code', 'KANDY');

            if ($main) {
                // Colombo charges a little more for kottu; large lime juice is off today.
                $db->table('branch_menu_prices')->insert([
                    $row(['branch_id' => $main->id, 'item_variant_id' => $variants['KOT-CHK']['Regular'], 'price' => 1300, 'is_available' => true]),
                    $row(['branch_id' => $main->id, 'item_variant_id' => $variants['BEV-LIME']['Large'], 'price' => null, 'is_available' => false]),
                ]);
            }

            $layout = array_filter([
                [$main, 'Main', ['T1' => 2, 'T2' => 4, 'T3' => 4, 'T4' => 6]],
                [$main, 'Terrace', ['P-01' => 4, 'P-02' => 4]],
                [$kandy, 'Kandy', ['K1' => 2, 'K2' => 4, 'K3' => 4, 'K4' => 8]],
            ], fn ($entry) => $entry[0] !== null);

            foreach ($layout as $f => [$branch, $floorName, $tables]) {
                $floor = $row(['branch_id' => $branch->id, 'name' => $floorName, 'sort_order' => $f]);
                $db->table('floors')->insert($floor);
                $t = 0;
                foreach ($tables as $code => $seats) {
                    $db->table('dining_tables')->insert($row(['branch_id' => $branch->id, 'floor_id' => $floor['id'],
                        'code' => $code, 'seats' => $seats, 'sort_order' => $t++]));
                }
            }

            return true;
        });
    }
}
