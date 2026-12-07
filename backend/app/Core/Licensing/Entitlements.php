<?php

namespace App\Core\Licensing;

use App\Core\Tenant\Tenant;
use App\Core\Tenant\TenantStatus;
use Illuminate\Support\Facades\DB;

/** Which modules a tenant may use: plan modules plus add-ons, minus unmet dependencies. */
class Entitlements
{
    /** @return list<string> module codes */
    public function for(Tenant $tenant): array
    {
        if ($tenant->status !== TenantStatus::Active) {
            return [];
        }

        $db = DB::connection('control');
        $today = now()->toDateString();

        $fromPlan = $db->table('tenant_subscriptions as s')
            ->join('plan_modules as pm', 'pm.plan_id', '=', 's.plan_id')
            ->where('s.tenant_id', $tenant->id)
            ->whereIn('s.status', ['active', 'trialing'])
            ->where('s.start_date', '<=', $today)
            ->where(fn ($q) => $q->whereNull('s.end_date')->orWhere('s.end_date', '>=', $today))
            ->where('pm.included', true)
            ->pluck('pm.module_id');

        $addOns = $db->table('tenant_module_licenses')
            ->where('tenant_id', $tenant->id)
            ->where('status', 'active')
            ->where('starts_at', '<=', now())
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->pluck('module_id');

        $granted = $db->table('platform_modules')->where('status', 'active')
            ->whereIn('id', $fromPlan->merge($addOns)->unique()->all())
            ->pluck('code', 'id')->all();

        $dependencies = $db->table('module_dependencies')->get();

        // Dropping a module can break another that needs it, so repeat until stable.
        do {
            $before = count($granted);
            foreach ($dependencies as $d) {
                if (isset($granted[$d->module_id]) && ! isset($granted[$d->required_module_id])) {
                    unset($granted[$d->module_id]);
                }
            }
        } while (count($granted) !== $before);

        $codes = array_values($granted);
        sort($codes);

        return $codes;
    }

    public function allows(Tenant $tenant, string $module): bool
    {
        return in_array($module, $this->for($tenant), true);
    }
}
