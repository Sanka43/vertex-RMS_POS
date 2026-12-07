<?php

use App\Core\Tenant\TenantManager;
use App\Modules\Business\Branch;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/** Shared setup for M3 tests: a demo tenant (owner, MAIN manager/cashier/kitchen, KANDY manager, sample menu). */
function m3Setup(object $t): void
{
    $t->pw = 'Demo-Pass-123!';
    config(['rms.demo_password' => $t->pw]);
    $t->tenant = $t->newTenant('Menu Cafe');
    expect(Artisan::call('rms:demo', ['--slug' => $t->tenant->slug]))->toBe(0);
    $t->in = fn (Closure $fn) => app(TenantManager::class)->run($t->tenant, $fn);
    $t->tokens = [];
    $t->as = function (string $who) use ($t): Closure {
        $t->tokens[$who] ??= $t->json('POST', '/api/v1/auth/login', ['email' => "{$who}@{$t->tenant->slug}.test", 'password' => $t->pw],
            ['X-Tenant' => $t->tenant->slug])->assertOk()->json('data.token');

        return function (string $method, string $uri, array $body = []) use ($t, $who) {
            app('auth')->forgetGuards();

            return $t->json($method, "/api/v1{$uri}", $body, ['X-Tenant' => $t->tenant->slug, 'Authorization' => 'Bearer '.$t->tokens[$who]]);
        };
    };
    [$t->main, $t->kandy] = ($t->in)(fn () => [
        Branch::query()->where('branch_code', 'MAIN')->firstOrFail(),
        Branch::query()->where('branch_code', 'KANDY')->firstOrFail(),
    ]);
    $t->biz = $t->main->business_id;
    $t->auditCount = fn () => ($t->in)(fn () => DB::connection('tenant')->table('audit_logs')->count());
}
