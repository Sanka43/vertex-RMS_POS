<?php

namespace App\Core\Licensing;

use App\Core\Tenant\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class SubscriptionService
{
    public function plan(string $code): object
    {
        return DB::connection('control')->table('subscription_plans')->where(['code' => $code, 'status' => 'active'])->first()
            ?? throw new InvalidArgumentException("Unknown plan '{$code}'. Has the platform catalog been seeded?");
    }

    public function subscribe(Tenant $tenant, string $planCode): void
    {
        $plan = $this->plan($planCode);
        $db = DB::connection('control');

        $db->transaction(function () use ($db, $tenant, $plan) {
            $db->table('tenant_subscriptions')->where('tenant_id', $tenant->id)->where('status', 'active')
                ->update(['status' => 'ended', 'end_date' => now()->toDateString(), 'updated_at' => now()]);

            $db->table('tenant_subscriptions')->insert([
                'id' => (string) Str::uuid7(),
                'tenant_id' => $tenant->id,
                'plan_id' => $plan->id,
                'status' => 'active',
                'start_date' => now()->toDateString(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });
    }
}
