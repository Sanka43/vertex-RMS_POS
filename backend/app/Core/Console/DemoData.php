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
            $this->info("Demo data already present in {$slug}.");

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

        $this->info("Demo tenant {$slug} ready. Users: owner|manager|cashier|kitchen|kandy.manager@{$slug}.test, password from DEMO_PASSWORD.");

        return self::SUCCESS;
    }
}
