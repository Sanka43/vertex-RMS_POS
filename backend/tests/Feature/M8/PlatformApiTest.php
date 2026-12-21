<?php

use App\Core\Licensing\Entitlements;
use App\Core\Tenant\Tenant;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/PlatformSetup.php';

beforeEach(function () {
    platformSetup($this);
    $this->admin = ($this->operator)('admin@platform.test');
});

it('signs in, describes the operator and signs out', function () {
    $me = ($this->p)($this->admin, 'GET', '/auth/me')->assertOk();
    expect($me->json('data.roles'))->toBe(['Platform Admin'])
        ->and($me->json('data.permissions'))->toBe(['platform.audit.view', 'platform.backups.view', 'platform.plans.view', 'platform.tenants.manage', 'platform.tenants.view']);

    ($this->p)($this->admin, 'POST', '/auth/logout')->assertOk();
    ($this->p)($this->admin, 'GET', '/auth/me')->assertStatus(401);
});

it('creates a tenant synchronously, then changes status, plan and modules with audit rows', function () {
    $created = ($this->p)($this->admin, 'POST', '/tenants', ['name' => 'Test Cafe', 'slug' => 'm8-test-cafe', 'plan_code' => 'starter', 'owner_name' => 'Nimal', 'owner_email' => 'Nimal@Cafe.test'])
        ->assertCreated();
    expect($created->json('data.status'))->toBe('active')
        ->and($created->json('data.plan_code'))->toBe('starter')
        ->and($created->json('data.owner_command'))->toBe('php artisan rms:tenant:owner m8-test-cafe nimal@cafe.test');
    $id = $created->json('data.id');
    $tenant = fn () => Tenant::query()->findOrFail($id);
    expect(app(Entitlements::class)->for($tenant()))->not->toContain('customers');

    ($this->p)($this->admin, 'POST', '/tenants', ['name' => 'Again', 'slug' => 'm8-test-cafe', 'plan_code' => 'starter', 'owner_name' => 'X', 'owner_email' => 'x@x.test'])
        ->assertStatus(409)->assertJsonPath('error.code', 'tenant_slug_taken');

    ($this->p)($this->admin, 'POST', "/tenants/{$id}/status", ['status' => 'suspended', 'reason' => 'Unpaid'])->assertOk()->assertJsonPath('data.status', 'suspended');
    ($this->p)($this->admin, 'POST', "/tenants/{$id}/status", ['status' => 'suspended', 'reason' => 'Again'])
        ->assertStatus(422)->assertJsonPath('error.code', 'invalid_transition');
    ($this->p)($this->admin, 'POST', "/tenants/{$id}/status", ['status' => 'active', 'reason' => 'Paid'])->assertOk();
    $history = DB::connection('control')->table('tenant_status_history')->where('tenant_id', $id)->orderBy('created_at')->get();
    expect($history->pluck('new_status')->all())->toBe(['active', 'suspended', 'active'])
        ->and($history->last()->changed_by)->not->toBeNull();

    ($this->p)($this->admin, 'PUT', "/tenants/{$id}/plan", ['plan_code' => 'standard'])->assertOk()->assertJsonPath('data.plan_code', 'standard');
    expect(app(Entitlements::class)->for($tenant()))->toContain('customers');

    // kds needs pos; dropping back to starter keeps pos, so a kds add-on is allowed, an orphan dependency is not.
    ($this->p)($this->admin, 'PUT', "/tenants/{$id}/plan", ['plan_code' => 'starter'])->assertOk();
    ($this->p)($this->admin, 'PUT', "/tenants/{$id}/modules", ['modules' => [['code' => 'kds', 'enabled' => true]]])
        ->assertOk()->assertJsonPath('data.module_licenses.0.code', 'kds');
    expect(app(Entitlements::class)->for($tenant()))->toContain('kds');

    $detail = ($this->p)($this->admin, 'GET', "/tenants/{$id}?stats=1")->assertOk();
    expect($detail->json('data.stats.businesses'))->toBe(0)
        ->and($detail->json('data.provisioning.status'))->toBe('completed')
        ->and(collect($detail->json('data.audit'))->pluck('action')->all())
        ->toEqualCanonicalizing(['tenant.create', 'tenant.status', 'tenant.status', 'tenant.plan', 'tenant.plan', 'tenant.modules']);
    expect(collect($detail->json('data.audit'))->where('action', 'tenant.plan')->map(fn ($a) => json_decode($a['metadata'], true)['old'])->values()->all())
        ->toEqualCanonicalizing(['starter', 'standard']);

    expect(($this->p)($this->admin, 'GET', "/audit?tenant_id={$id}&action=tenant.status")->assertOk()->json('meta.total'))->toBe(2);
});

it('refuses a module add-on whose dependency the tenant lacks', function () {
    $tenant = $this->newTenant('Dep Cafe', 'starter');
    // Remove pos from the tenant's plan view: give a plan-less tenant a kds add-on by ending its subscription.
    DB::connection('control')->table('tenant_subscriptions')->where('tenant_id', $tenant->id)->update(['status' => 'ended']);

    ($this->p)($this->admin, 'PUT', "/tenants/{$tenant->id}/modules", ['modules' => [['code' => 'kds', 'enabled' => true]]])
        ->assertStatus(422)->assertJsonPath('error.code', 'module_dependency_missing');
    expect(DB::connection('control')->table('tenant_module_licenses')->where('tenant_id', $tenant->id)->count())->toBe(0);
});

it('lists plans with modules, modules with dependencies, and filters tenants', function () {
    $this->newTenant('Filter Cafe', 'starter');

    $plans = collect(($this->p)($this->admin, 'GET', '/plans')->assertOk()->json('data'))->keyBy('code');
    expect($plans['starter']['modules'])->not->toContain('customers')->and($plans['standard']['modules'])->toContain('customers');
    $modules = collect(($this->p)($this->admin, 'GET', '/modules')->assertOk()->json('data'))->keyBy('code');
    expect($modules['reports']['requires'])->toBe(['pos']);

    expect(($this->p)($this->admin, 'GET', '/tenants?q=filter&status=active')->assertOk()->json('meta.total'))->toBe(1)
        ->and(($this->p)($this->admin, 'GET', '/tenants?status=suspended')->assertOk()->json('meta.total'))->toBe(0);
});
