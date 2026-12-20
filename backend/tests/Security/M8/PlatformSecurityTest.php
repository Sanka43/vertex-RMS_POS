<?php

use App\Core\Platform\PlatformAccessToken;
use App\Core\Platform\PlatformUser;
use App\Core\Tenant\ProvisioningFailed;
use App\Core\Tenant\TenantProvisioner;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

require_once __DIR__.'/../../Feature/M8/PlatformSetup.php';

beforeEach(function () {
    platformSetup($this);
    $this->admin = ($this->operator)('admin@platform.test');
});

it('rejects tenant tokens on platform routes and platform tokens on tenant routes', function () {
    $tenant = $this->newTenant('Token Cafe');
    $demoPw = 'Demo-Pass-123!';
    config(['rms.demo_password' => $demoPw]);
    expect(Artisan::call('rms:demo', ['--slug' => $tenant->slug]))->toBe(0);
    $tenantToken = $this->postJson('/api/v1/auth/login', ['email' => "owner@{$tenant->slug}.test", 'password' => $demoPw], ['X-Tenant' => $tenant->slug])
        ->assertOk()->json('data.token');

    ($this->p)($tenantToken, 'GET', '/auth/me')->assertStatus(401);
    ($this->p)($tenantToken, 'GET', '/tenants')->assertStatus(401);

    app('auth')->forgetGuards();
    $this->getJson('/api/v1/auth/me', ['X-Tenant' => $tenant->slug, 'Authorization' => "Bearer {$this->admin}"])->assertStatus(401);
    app('auth')->forgetGuards();
    $this->getJson('/api/v1/auth/me', ['X-Tenant' => $tenant->slug, 'Authorization' => "Bearer {$tenantToken}"])->assertOk();
});

it('never lists database names, hosts or credentials', function () {
    $tenant = $this->newTenant('Secret Cafe');
    $db = $tenant->database;
    $body = ($this->p)($this->admin, 'GET', '/tenants')->assertOk()->getContent()
        .($this->p)($this->admin, 'GET', "/tenants/{$tenant->id}")->assertOk()->getContent();

    expect($body)->not->toContain($db->database_name)->not->toContain($db->password_encrypted)->not->toContain('username')->not->toContain('"host"');
});

it('gives Platform Support 403 on every mutation but lets it read', function () {
    $tenant = $this->newTenant('Support Cafe');
    $support = ($this->operator)('support@platform.test', 'Platform Support');

    ($this->p)($support, 'GET', '/tenants')->assertOk();
    ($this->p)($support, 'GET', "/tenants/{$tenant->id}")->assertOk();
    ($this->p)($support, 'GET', '/audit')->assertOk();
    ($this->p)($support, 'POST', '/tenants', ['name' => 'X', 'plan_code' => 'starter', 'owner_name' => 'X', 'owner_email' => 'x@x.test'])->assertForbidden();
    ($this->p)($support, 'POST', "/tenants/{$tenant->id}/status", ['status' => 'suspended', 'reason' => 'x'])->assertForbidden();
    ($this->p)($support, 'PUT', "/tenants/{$tenant->id}/plan", ['plan_code' => 'starter'])->assertForbidden();
    ($this->p)($support, 'PUT', "/tenants/{$tenant->id}/modules", ['modules' => [['code' => 'kds', 'enabled' => true]]])->assertForbidden();
});

it('treats a wrong password and an unknown email the same and throttles logins', function () {
    RateLimiter::clear('platform|admin@platform.test|127.0.0.1');
    $wrong = $this->postJson('/api/v1/platform/auth/login', ['email' => 'admin@platform.test', 'password' => 'nope-nope-nope']);
    $unknown = $this->postJson('/api/v1/platform/auth/login', ['email' => 'ghost@platform.test', 'password' => 'nope-nope-nope']);
    expect($wrong->status())->toBe(401)->and($unknown->status())->toBe(401)
        ->and($wrong->json('error'))->toBe($unknown->json('error'));

    foreach (range(1, 4) as $i) {
        $this->postJson('/api/v1/platform/auth/login', ['email' => 'admin@platform.test', 'password' => 'nope-nope-nope']);
    }
    $this->postJson('/api/v1/platform/auth/login', ['email' => 'admin@platform.test', 'password' => $this->ppw])->assertStatus(429);
});

it('refuses expired tokens and tokens of disabled operators', function () {
    [$id] = explode('|', $this->admin);
    PlatformAccessToken::query()->whereKey($id)->update(['expires_at' => now()->subMinute()]);
    ($this->p)($this->admin, 'GET', '/auth/me')->assertStatus(401);

    RateLimiter::clear('platform|admin@platform.test|127.0.0.1');
    app('auth')->forgetGuards();
    $fresh = $this->postJson('/api/v1/platform/auth/login', ['email' => 'admin@platform.test', 'password' => $this->ppw])->assertOk()->json('data.token');
    PlatformUser::query()->where('email', 'admin@platform.test')->update(['status' => 'disabled']);
    ($this->p)($fresh, 'GET', '/auth/me')->assertStatus(401);
});

it('does not return the raw provisioning error, which names the host, database and role', function () {
    $tenant = $this->newTenant('Broken Cafe');
    $raw = "SQLSTATE[08006] (Connection: tenant_admin, Host: db.internal, Port: 5432, Database: {$tenant->database->database_name})";
    $tenant->provisioning()->update(['status' => 'failed', 'step' => 'migrate', 'error_message' => $raw]);

    $res = ($this->p)(($this->operator)('support@platform.test', 'Platform Support'), 'GET', "/tenants/{$tenant->id}")->assertOk();
    expect($res->getContent())->not->toContain('db.internal')->not->toContain($tenant->database->database_name)->not->toContain('SQLSTATE')
        ->and($res->json('data.provisioning.error_message'))->toContain("'migrate'")->toContain("rms:tenant:provision {$tenant->slug}");
});

it('keeps the role on a password reset, ends open sessions and replaces the role only when asked', function () {
    $reset = fn (array $args) => $this->artisan('rms:platform:user', ['email' => 'support@platform.test'] + $args)
        ->expectsQuestion('Password (min 12 characters)', $this->ppw)->assertExitCode(0)->run();
    $roles = fn () => PlatformUser::query()->where('email', 'support@platform.test')->firstOrFail()->roleNames();
    $old = ($this->operator)('support@platform.test', 'Platform Support');

    $reset([]);
    expect($roles())->toBe(['Platform Support']);
    ($this->p)($old, 'GET', '/auth/me')->assertStatus(401);
    ($this->p)($this->admin, 'GET', '/auth/me')->assertOk();

    $reset(['--role' => 'Platform Admin']);
    expect($roles())->toBe(['Platform Admin']);
    $reset(['--role' => 'Platform Support']);
    expect($roles())->toBe(['Platform Support']);
});

it('audits a plan change even when the migration after it fails', function () {
    $tenant = $this->newTenant('Plan Cafe', 'starter');
    $this->partialMock(TenantProvisioner::class, fn ($m) => $m->shouldReceive('migrate')->andThrow(new ProvisioningFailed('boom rms_secret_db')));

    $res = ($this->p)($this->admin, 'PUT', "/tenants/{$tenant->id}/plan", ['plan_code' => 'standard']);
    expect($res->status())->toBe(500)->and($res->getContent())->not->toContain('rms_secret_db')
        ->and(DB::connection('control')->table('platform_audit_logs')->where(['entity_id' => $tenant->id, 'action' => 'tenant.plan'])->count())->toBe(1);
});
