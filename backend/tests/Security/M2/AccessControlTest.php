<?php

use App\Core\Tenant\TenantManager;
use App\Modules\Business\Branch;
use App\Modules\Users\Role;
use App\Modules\Users\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

const M2_PASSWORD = 'Demo-Pass-123!';

beforeEach(function () {
    config(['rms.demo_password' => M2_PASSWORD]);
    $this->t = $this->newTenant('Alpha Cafe');
    expect(Artisan::call('rms:demo', ['--slug' => $this->t->slug]))->toBe(0);
    $this->tenants = app(TenantManager::class);
    $this->in = fn (Closure $fn) => $this->tenants->run($this->t, $fn);
    $this->email = fn (string $who) => "{$who}@{$this->t->slug}.test";
});

/** Fresh guards per call so Sanctum does not reuse the previous request's user. */
function m2call($test, string $method, string $uri, ?string $token, array $body = [], ?string $slug = null)
{
    app('auth')->forgetGuards();
    $headers = ['X-Tenant' => $slug ?? $test->t->slug, 'Accept' => 'application/json'];
    if ($token) {
        $headers['Authorization'] = "Bearer {$token}";
    }

    return $test->json($method, "/api/v1{$uri}", $body, $headers);
}

function m2login($test, string $who): string
{
    $res = m2call($test, 'POST', '/auth/login', null, ['email' => ($test->email)($who), 'password' => M2_PASSWORD]);
    $res->assertOk();

    return $res->json('data.token');
}

function m2user($test, string $who): User
{
    return ($test->in)(fn () => User::query()->where('email', ($test->email)($who))->firstOrFail());
}

function m2branch($test, string $code): Branch
{
    return ($test->in)(fn () => Branch::query()->where('branch_code', $code)->firstOrFail());
}

function m2role($test, string $name): Role
{
    return ($test->in)(fn () => Role::query()->where('name', $name)->firstOrFail());
}

// ---- Login -------------------------------------------------------------------

it('signs in with the right password and returns me', function () {
    $token = m2login($this, 'owner');

    m2call($this, 'GET', '/auth/me', $token)->assertOk()
        ->assertJsonPath('data.user.email', ($this->email)('owner'))
        ->assertJsonCount(2, 'data.branches');
});

it('rejects a wrong password and an unknown email with the same answer', function () {
    foreach ([[($this->email)('owner'), 'wrong-password-1'], ['nobody@x.test', M2_PASSWORD]] as [$email, $pw]) {
        m2call($this, 'POST', '/auth/login', null, ['email' => $email, 'password' => $pw])
            ->assertStatus(401)->assertJsonPath('error.code', 'invalid_credentials');
    }
});

it('rejects requests without a token', function () {
    m2call($this, 'GET', '/auth/me', null)->assertStatus(401);
    m2call($this, 'GET', '/users', null)->assertStatus(401);
});

it('revokes the token on logout', function () {
    $token = m2login($this, 'owner');
    m2call($this, 'POST', '/auth/logout', $token)->assertOk();
    m2call($this, 'GET', '/auth/me', $token)->assertStatus(401);
});

it('refuses login and existing tokens once a user is disabled', function () {
    $cashier = m2login($this, 'cashier');
    $owner = m2login($this, 'owner');
    m2call($this, 'GET', '/auth/me', $cashier)->assertOk();

    m2call($this, 'PATCH', '/users/'.m2user($this, 'cashier')->id, $owner, ['status' => 'disabled'])->assertOk();

    m2call($this, 'GET', '/auth/me', $cashier)->assertStatus(401);
    m2call($this, 'POST', '/auth/login', null, ['email' => ($this->email)('cashier'), 'password' => M2_PASSWORD])
        ->assertStatus(401)->assertJsonPath('error.code', 'invalid_credentials');
});

it('refuses an old token when a user is disabled directly in the database', function () {
    $cashier = m2login($this, 'cashier');
    ($this->in)(fn () => User::query()->where('email', ($this->email)('cashier'))->update(['status' => 'disabled']));

    m2call($this, 'GET', '/auth/me', $cashier)->assertStatus(401);
});

it('records failed and successful logins', function () {
    m2call($this, 'POST', '/auth/login', null, ['email' => ($this->email)('owner'), 'password' => 'wrong-password-1']);
    m2login($this, 'owner');

    $rows = ($this->in)(fn () => DB::connection('tenant')->table('login_history')->pluck('login_status')->all());
    expect($rows)->toContain('failed')->toContain('success');
});

// ---- Tenant isolation --------------------------------------------------------

it('refuses a token from tenant A on tenant B', function () {
    $other = $this->newTenant('Beta Grill');
    Artisan::call('rms:demo', ['--slug' => $other->slug]);

    $tokenA = m2login($this, 'owner');
    m2call($this, 'GET', '/auth/me', $tokenA, slug: $other->slug)->assertStatus(401);
    m2call($this, 'GET', '/users', $tokenA, slug: $other->slug)->assertStatus(401);

    m2call($this, 'POST', '/auth/login', null, ['email' => ($this->email)('owner'), 'password' => M2_PASSWORD], $other->slug)
        ->assertStatus(401);
});

it('answers 404 for an unknown tenant', function () {
    m2call($this, 'GET', '/tenant', null, slug: 'no-such-tenant')->assertStatus(404);
});

// ---- Branch scope ------------------------------------------------------------

it('shows a branch manager only their own branch, users and audit rows', function () {
    $owner = m2login($this, 'owner');
    $kandyMgr = m2login($this, 'kandy.manager');
    $kandy = m2branch($this, 'KANDY');
    $main = m2branch($this, 'MAIN');

    m2call($this, 'PATCH', "/branches/{$main->id}", $owner, ['phone' => '+94112999999'])->assertOk();
    m2call($this, 'PATCH', "/branches/{$kandy->id}", $owner, ['phone' => '+94812999999'])->assertOk();

    $branches = m2call($this, 'GET', '/branches', $kandyMgr)->assertOk()->json('data');
    expect(collect($branches)->pluck('id')->all())->toBe([$kandy->id]);

    $emails = collect(m2call($this, 'GET', '/users', $kandyMgr)->assertOk()->json('data'))->pluck('email')->all();
    expect($emails)->toBe([($this->email)('kandy.manager')]);

    $audit = collect(m2call($this, 'GET', '/audit-logs', $kandyMgr)->assertOk()->json('data'));
    expect($audit)->not->toBeEmpty()
        ->and($audit->pluck('branch_id')->unique()->values()->all())->toBe([$kandy->id]);

    m2call($this, 'GET', "/branches/{$main->id}", $kandyMgr)->assertStatus(403);
    m2call($this, 'PATCH', "/branches/{$main->id}", $kandyMgr, ['name' => 'Hijack'])->assertStatus(403);
    m2call($this, 'GET', "/branches/{$kandy->id}", $kandyMgr)->assertOk();
});

it('stops a branch manager editing tax or users of another branch', function () {
    $kandyMgr = m2login($this, 'kandy.manager');
    $main = m2branch($this, 'MAIN');
    $profile = ($this->in)(fn () => $main->taxProfiles()->firstOrFail());

    m2call($this, 'POST', "/branches/{$main->id}/tax-profiles", $kandyMgr, ['tax_name' => 'X', 'rate' => 1])->assertStatus(403);
    m2call($this, 'PATCH', "/branches/{$main->id}/tax-profiles/{$profile->id}", $kandyMgr, ['rate' => 0])->assertStatus(403);
    m2call($this, 'PATCH', '/users/'.m2user($this, 'cashier')->id, $kandyMgr, ['name' => 'Renamed'])->assertStatus(403);
    m2call($this, 'PATCH', '/users/'.m2user($this, 'cashier')->id, $kandyMgr, ['status' => 'disabled'])->assertStatus(403);
});

// ---- Privilege escalation ----------------------------------------------------

it('stops a manager granting Owner or any role outside their branch', function () {
    $mgr = m2login($this, 'manager');
    $main = m2branch($this, 'MAIN');
    $base = ['name' => 'Evil', 'password' => 'Long-pass-123', 'email' => 'evil@x.test'];

    m2call($this, 'POST', '/users', $mgr, $base + ['roles' => [['role_id' => m2role($this, 'Owner')->id, 'branch_id' => $main->id]]])->assertStatus(403);
    m2call($this, 'POST', '/users', $mgr, $base + ['roles' => [['role_id' => m2role($this, 'Cashier')->id]]])->assertStatus(403);
    m2call($this, 'POST', '/users', $mgr, $base + ['roles' => [['role_id' => m2role($this, 'Cashier')->id, 'branch_id' => m2branch($this, 'KANDY')->id]]])->assertStatus(403);

    m2call($this, 'POST', '/users', $mgr, $base + ['roles' => [['role_id' => m2role($this, 'Cashier')->id, 'branch_id' => $main->id]]])->assertCreated();
});

it('stops a manager promoting an existing user to Owner', function () {
    $mgr = m2login($this, 'manager');
    m2call($this, 'PATCH', '/users/'.m2user($this, 'cashier')->id, $mgr, ['roles' => [['role_id' => m2role($this, 'Owner')->id, 'branch_id' => m2branch($this, 'MAIN')->id]]])
        ->assertStatus(403);
});

it('stops a manager editing the owner', function () {
    $mgr = m2login($this, 'manager');
    m2call($this, 'PATCH', '/users/'.m2user($this, 'owner')->id, $mgr, ['password' => 'Taken-over-123'])->assertStatus(403);
    m2call($this, 'PATCH', '/users/'.m2user($this, 'owner')->id, $mgr, ['status' => 'disabled'])->assertStatus(403);
});

it('stops anyone changing their own roles or status', function () {
    $owner = m2login($this, 'owner');
    $me = m2user($this, 'owner');

    m2call($this, 'PATCH', "/users/{$me->id}", $owner, ['status' => 'disabled'])->assertStatus(422);
    m2call($this, 'PATCH', "/users/{$me->id}", $owner, ['roles' => [['role_id' => m2role($this, 'Cashier')->id]]])->assertStatus(422);
});

it('stops a manager creating or editing roles', function () {
    $mgr = m2login($this, 'manager');
    m2call($this, 'POST', '/roles', $mgr, ['name' => 'Super', 'permissions' => ['roles.manage']])->assertStatus(403);
    m2call($this, 'PUT', '/roles/'.m2role($this, 'Cashier')->id, $mgr, ['name' => 'Cashier', 'permissions' => ['users.manage']])->assertStatus(403);
});

it('refuses edits to built-in roles even for the owner', function () {
    $owner = m2login($this, 'owner');
    m2call($this, 'PUT', '/roles/'.m2role($this, 'Cashier')->id, $owner, ['name' => 'Cashier', 'permissions' => ['users.manage']])->assertStatus(422);
});

// ---- Permission 403s per route group -----------------------------------------

it('gives a cashier 403 on every protected route group', function () {
    $cashier = m2login($this, 'cashier');
    $main = m2branch($this, 'MAIN');

    $routes = [
        ['GET', '/businesses'], ['POST', '/businesses'], ['PATCH', "/businesses/{$main->business_id}"],
        ['POST', '/branches'], ['PATCH', "/branches/{$main->id}"],
        ['POST', "/branches/{$main->id}/tax-profiles"],
        ['GET', '/users'], ['POST', '/users'], ['PATCH', '/users/'.m2user($this, 'kitchen')->id],
        ['GET', '/roles'], ['POST', '/roles'], ['PUT', '/roles/'.m2role($this, 'Kitchen')->id], ['GET', '/permissions'],
        ['GET', '/audit-logs'],
    ];

    foreach ($routes as [$method, $uri]) {
        expect(m2call($this, $method, $uri, $cashier)->status())->toBe(403, "{$method} {$uri}");
    }

    m2call($this, 'GET', '/branches', $cashier)->assertOk();
    m2call($this, 'GET', "/branches/{$main->id}/tax-profiles", $cashier)->assertOk();
});

it('gives a manager 403 on business.manage but allows roles.view and audit.view', function () {
    $mgr = m2login($this, 'manager');
    m2call($this, 'POST', '/businesses', $mgr, ['name' => 'X', 'business_code' => 'X1'])->assertStatus(403);
    m2call($this, 'GET', '/roles', $mgr)->assertOk();
    m2call($this, 'GET', '/audit-logs', $mgr)->assertOk();
});

// ---- Audit log ---------------------------------------------------------------

it('writes audit rows for changes and keeps secrets out of them', function () {
    $owner = m2login($this, 'owner');
    $main = m2branch($this, 'MAIN');

    m2call($this, 'PATCH', "/branches/{$main->id}", $owner, ['name' => 'Colombo HQ'])->assertOk();
    m2call($this, 'POST', "/branches/{$main->id}/tax-profiles", $owner, ['tax_name' => 'SSCL', 'rate' => 2.5])->assertCreated();
    m2call($this, 'PATCH', '/users/'.m2user($this, 'cashier')->id, $owner, ['password' => 'Brand-new-pass-1'])->assertOk();

    $rows = ($this->in)(fn () => DB::connection('tenant')->table('audit_logs')->get());
    expect($rows->pluck('entity_type')->all())->toContain('branches', 'branch_tax_profiles', 'users')
        ->and($rows->pluck('action')->all())->toContain('updated', 'created', 'password_changed');

    $update = $rows->firstWhere('entity_type', 'branches');
    expect(json_decode($update->new_values, true))->toBe(['name' => 'Colombo HQ'])
        ->and($update->user_id)->toBe(m2user($this, 'owner')->id);

    $all = $rows->map(fn ($r) => $r->old_values.$r->new_values)->implode('');
    expect($all)->not->toContain('password_hash')->not->toContain('Brand-new-pass-1');

    m2call($this, 'GET', '/audit-logs', $owner)->assertOk()->assertJsonPath('meta.total', $rows->count());
});

it('refuses UPDATE, DELETE and TRUNCATE on audit_logs and login_history for the runtime role', function () {
    m2call($this, 'PATCH', '/branches/'.m2branch($this, 'MAIN')->id, m2login($this, 'owner'), ['name' => 'X'])->assertOk();

    foreach (['audit_logs', 'login_history'] as $table) {
        foreach (["UPDATE {$table} SET created_at = now()", "DELETE FROM {$table}", "TRUNCATE {$table}"] as $sql) {
            expect(fn () => ($this->in)(fn () => DB::connection('tenant')->statement($sql)))->toThrow(Exception::class);
        }
        expect(($this->in)(fn () => DB::connection('tenant')->table($table)->count()))->toBeGreaterThan(0);
    }
});

it('refuses audit changes even for a privileged role (trigger)', function () {
    m2call($this, 'PATCH', '/branches/'.m2branch($this, 'MAIN')->id, m2login($this, 'owner'), ['name' => 'X'])->assertOk();
    $c = DB::connection('provisioner')->getConfig();
    $pdo = new PDO("pgsql:host={$c['host']};port={$c['port']};dbname={$this->t->database->database_name}", $c['username'], $c['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

    foreach (["UPDATE audit_logs SET action = 'x'", 'DELETE FROM audit_logs', 'TRUNCATE audit_logs'] as $sql) {
        expect(fn () => $pdo->exec($sql))->toThrow(PDOException::class);
    }
    $pdo = null;
});
