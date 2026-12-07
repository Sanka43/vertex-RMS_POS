<?php

use App\Core\Licensing\Entitlements;
use App\Core\Tenant\InvalidTenantTransition;
use App\Core\Tenant\ProvisioningFailed;
use App\Core\Tenant\TenantManager;
use App\Core\Tenant\TenantProvisioner;
use App\Core\Tenant\TenantStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('provisions an active tenant with its own database', function () {
    $tenant = $this->newTenant('Cafe One');

    expect($tenant->status)->toBe(TenantStatus::Active)
        ->and($tenant->provisioning->status)->toBe('completed');

    $current = app(TenantManager::class)->run($tenant, fn () => DB::connection('tenant')->selectOne('select current_database() d')->d);
    expect($current)->toBe($tenant->database->database_name);
});

it('stores database credentials encrypted and hidden', function () {
    $tenant = $this->newTenant('Cafe One');
    $raw = DB::connection('control')->table('tenant_database_connections')->first();

    expect($raw->password_encrypted)->not->toBe($tenant->database->password_encrypted)
        ->and($tenant->database->toArray())->not->toHaveKeys(['username_encrypted', 'password_encrypted']);
});

it('can be run again without harm', function () {
    $tenant = $this->newTenant('Cafe One');
    $tenant->provisioning->update(['completed_steps' => []]);

    app(TenantProvisioner::class)->provision($tenant);

    expect($tenant->refresh()->status)->toBe(TenantStatus::Active)
        ->and(DB::connection('control')->table('tenant_subscriptions')->where('status', 'active')->count())->toBe(1);
});

it('records a failed step and resumes from it', function () {
    $provisioner = app(TenantProvisioner::class);
    $tenant = $provisioner->register('Cafe One');
    $tenant->provisioning->update(['plan_code' => 'missing']);

    expect(fn () => $provisioner->provision($tenant))->toThrow(ProvisioningFailed::class);

    $job = $tenant->provisioning()->first();
    expect($job->status)->toBe('failed')
        ->and($job->step)->toBe('subscribe')
        ->and($job->completed_steps)->toBe(['create_role', 'create_database', 'migrate']);

    $job->update(['plan_code' => 'standard']);
    $provisioner->provision($tenant);

    expect($tenant->refresh()->status)->toBe(TenantStatus::Active);
});

it('suspends and reactivates, keeping history', function () {
    $tenant = $this->newTenant('Cafe One');

    $tenant->transitionTo(TenantStatus::Suspended, 'Unpaid');
    expect(app(Entitlements::class)->for($tenant))->toBe([]);
    $this->getJson('/api/v1/tenant', ['X-Tenant' => $tenant->slug])->assertStatus(403)->assertJsonPath('error.code', 'tenant_unavailable');

    $tenant->transitionTo(TenantStatus::Active);
    $this->getJson('/api/v1/tenant', ['X-Tenant' => $tenant->slug])->assertOk()->assertJsonPath('data.name', 'Cafe One');

    expect(DB::connection('control')->table('tenant_status_history')->count())->toBe(3);
    expect(fn () => $tenant->transitionTo(TenantStatus::Provisioning))->toThrow(InvalidTenantTransition::class);
});

it('resolves entitlements from plan, add-ons and dependencies', function () {
    $tenant = $this->newTenant('Cafe One', 'starter');
    $entitlements = app(Entitlements::class);

    expect($entitlements->allows($tenant, 'pos'))->toBeTrue()
        ->and($entitlements->allows($tenant, 'kds'))->toBeFalse();

    $db = DB::connection('control');
    $db->table('tenant_module_licenses')->insert([
        'id' => (string) Str::uuid7(),
        'tenant_id' => $tenant->id,
        'module_id' => $db->table('platform_modules')->where('code', 'kds')->value('id'),
        'starts_at' => now()->subMinute(),
    ]);
    expect($entitlements->allows($tenant, 'kds'))->toBeTrue();

    // Without menu, everything that depends on it goes too.
    $db->table('platform_modules')->where('code', 'menu')->update(['status' => 'disabled']);
    expect($entitlements->for($tenant))->toBe(['foundation', 'tables']);
});

it('answers unknown tenants with the standard error shape', function () {
    $this->getJson('/api/v1/tenant', ['X-Tenant' => 'nobody'])
        ->assertNotFound()
        ->assertJsonPath('success', false)
        ->assertJsonPath('error.code', 'tenant_not_found')
        ->assertJsonStructure(['meta' => ['request_id']]);
});
