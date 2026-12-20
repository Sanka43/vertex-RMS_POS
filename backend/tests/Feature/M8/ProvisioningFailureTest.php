<?php

/*
 * M8 QA: POST /platform/tenants when provisioning fails part-way (docs/m8-spec.md decision 14).
 * NOT YET RUN when written (2026-12-20): the test databases were in use by another run.
 */

use App\Core\Tenant\ProvisioningJob;
use App\Core\Tenant\Tenant;
use App\Core\Tenant\TenantProvisioner;
use App\Core\Tenant\TenantStatus;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/PlatformSetup.php';

beforeEach(function () {
    platformSetup($this);
    $this->admin = ($this->operator)('admin@platform.test');
});

it('answers 422 provisioning_failed, records the step and can be resumed', function () {
    // The request validates plan_code, so the job row is spoiled as it is created: 'subscribe' then fails for real.
    ProvisioningJob::creating(function (ProvisioningJob $job) {
        $job->plan_code = 'missing';
    });

    $response = ($this->p)($this->admin, 'POST', '/tenants', [
        'name' => 'Broken Cafe', 'slug' => 'broken-cafe', 'plan_code' => 'standard',
        'owner_name' => 'Owner', 'owner_email' => 'Owner@Broken.test',
    ]);

    $tenant = Tenant::query()->where('slug', 'broken-cafe')->firstOrFail();

    $response->assertStatus(422)
        ->assertJsonPath('success', false)
        ->assertJsonPath('error.code', 'provisioning_failed')
        ->assertJsonPath('error.details.tenant_id', $tenant->id)
        ->assertJsonPath('error.details.step', 'subscribe');

    // The retry command is shown; database names and credentials never are.
    expect($response->json('message'))->toContain('rms:tenant:provision broken-cafe')
        ->and($response->getContent())->not->toContain($tenant->database->database_name)
        ->and($response->getContent())->not->toContain($tenant->database->password_encrypted);

    $job = $tenant->provisioning()->firstOrFail();
    expect($tenant->status)->toBe(TenantStatus::Provisioning)
        ->and($job->status)->toBe('failed')
        ->and($job->step)->toBe('subscribe')
        ->and($job->completed_steps)->toBe(['create_role', 'create_database', 'migrate']);

    $audit = DB::connection('control')->table('platform_audit_logs');
    expect((clone $audit)->where('action', 'tenant.create_failed')->where('entity_id', $tenant->id)->count())->toBe(1)
        ->and((clone $audit)->where('action', 'tenant.create')->count())->toBe(0);

    // The slug stays reserved, so trying again cannot create a second tenant.
    ($this->p)($this->admin, 'POST', '/tenants', [
        'name' => 'Broken Cafe', 'slug' => 'broken-cafe', 'plan_code' => 'standard',
        'owner_name' => 'Owner', 'owner_email' => 'owner@broken.test',
    ])->assertStatus(409)->assertJsonPath('error.code', 'tenant_slug_taken');

    // Once the cause is gone, the same job finishes.
    $job->update(['plan_code' => 'standard']);
    app(TenantProvisioner::class)->provision($tenant);
    expect($tenant->refresh()->status)->toBe(TenantStatus::Active);
});
