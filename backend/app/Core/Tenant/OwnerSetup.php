<?php

namespace App\Core\Tenant;

use App\Core\Authorization\PermissionCatalog;
use App\Modules\Business\Branch;
use App\Modules\Business\Business;
use App\Modules\Inventory\DefaultUnits;
use App\Modules\Users\Role;
use App\Modules\Users\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/** First business, first branch and a tenant-wide Owner. Run while connected to the tenant. */
class OwnerSetup
{
    public function __construct(private TenantManager $tenants) {}

    public function run(Tenant $tenant, string $name, string $email, string $password): User
    {
        return $this->tenants->run($tenant, fn () => DB::connection('tenant')->transaction(function () use ($tenant, $name, $email, $password) {
            $email = Str::lower($email);

            if (User::query()->where('email', $email)->exists()) {
                throw new RuntimeException("A user with {$email} already exists in {$tenant->slug}.");
            }

            $business = Business::query()->orderBy('created_at')->first() ?? Business::create([
                'name' => $tenant->name,
                'business_code' => Str::upper(Str::limit(Str::slug($tenant->slug, ''), 20, '')),
                'country_code' => config('rms.default_country'),
                'base_currency' => config('rms.default_currency'),
                'timezone' => config('rms.default_timezone'),
            ]);

            DefaultUnits::seed($business->id);
            DefaultUnits::seedConversions($business->id);

            if (! Branch::query()->where('business_id', $business->id)->exists()) {
                Branch::create([
                    'business_id' => $business->id,
                    'branch_code' => 'MAIN',
                    'name' => 'Main branch',
                    'timezone' => $business->timezone,
                    'currency' => $business->base_currency,
                ]);
            }

            $role = Role::query()->where('name', PermissionCatalog::OWNER)->first()
                ?? throw new RuntimeException('Owner role missing: run rms:tenant:migrate first.');

            $user = User::create(['name' => $name, 'email' => $email, 'password_hash' => $password, 'status' => 'active']);
            $user->assignments()->create(['role_id' => $role->id, 'business_id' => null, 'branch_id' => null]);

            return $user;
        }));
    }
}
