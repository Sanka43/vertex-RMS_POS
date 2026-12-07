<?php

use App\Core\Tenant\TenantManager;
use App\Modules\Business\Branch;
use App\Modules\Users\Role;
use App\Modules\Users\User;
use Illuminate\Support\Facades\Artisan;

// Scope of what branch- and business-scoped viewers can read: role assignments on /users (L2)
// and rows on /audit-logs.

beforeEach(function () {
    $this->pw = 'Demo-Pass-123!';
    config(['rms.demo_password' => $this->pw]);
    $this->t = $this->newTenant('Scope Cafe');
    expect(Artisan::call('rms:demo', ['--slug' => $this->t->slug]))->toBe(0);
    $this->in = fn (Closure $fn) => app(TenantManager::class)->run($this->t, $fn);
    $this->email = fn (string $who) => "{$who}@{$this->t->slug}.test";
    $this->call = function (string $method, string $uri, ?string $token, array $body = []) {
        app('auth')->forgetGuards();
        $headers = ['X-Tenant' => $this->t->slug, 'Accept' => 'application/json'];
        if ($token) {
            $headers['Authorization'] = "Bearer {$token}";
        }

        return $this->json($method, "/api/v1{$uri}", $body, $headers);
    };
    $this->login = fn (string $who) => ($this->call)('POST', '/auth/login', null, ['email' => ($this->email)($who), 'password' => $this->pw])
        ->assertOk()->json('data.token');

    [$this->main, $this->kandy] = ($this->in)(fn () => [
        Branch::query()->where('branch_code', 'MAIN')->firstOrFail(),
        Branch::query()->where('branch_code', 'KANDY')->firstOrFail(),
    ]);

    // A Manager over the whole business (no branch), to check business-wide scope.
    ($this->in)(function () {
        $user = User::create(['name' => 'Biz Manager', 'email' => ($this->email)('biz.manager'), 'password_hash' => $this->pw, 'status' => 'active']);
        $user->assignments()->create(['role_id' => Role::query()->where('name', 'Manager')->value('id'), 'business_id' => $this->main->business_id, 'branch_id' => null]);
    });
});

it('L2: shows a scoped viewer only the role assignments inside their scope', function () {
    // The cashier works at MAIN, also at KANDY, and holds one business-wide role.
    $cashier = ($this->in)(function () {
        $user = User::query()->where('email', ($this->email)('cashier'))->firstOrFail();
        $roleId = Role::query()->where('name', 'Cashier')->value('id');
        $user->assignments()->create(['role_id' => $roleId, 'business_id' => $this->kandy->business_id, 'branch_id' => $this->kandy->id]);
        $user->assignments()->create(['role_id' => $roleId, 'business_id' => $this->main->business_id, 'branch_id' => null]);

        return $user;
    });

    $assignmentsSeenBy = function (string $who) use ($cashier) {
        $users = collect(($this->call)('GET', '/users', ($this->login)($who))->assertOk()->json('data'));
        $row = $users->firstWhere('id', $cashier->id);
        expect($row)->not->toBeNull();

        return collect($row['assignments'])->pluck('branch_id')->sort()->values()->all();
    };

    // Branch-scoped: only the KANDY assignment; MAIN and business-wide stay hidden.
    expect($assignmentsSeenBy('kandy.manager'))->toBe([$this->kandy->id]);

    // Business-scoped: both branches plus the business-wide (null branch) one.
    expect($assignmentsSeenBy('biz.manager'))->toEqualCanonicalizing([null, $this->main->id, $this->kandy->id]);

    // Tenant-wide owner sees everything.
    expect($assignmentsSeenBy('owner'))->toHaveCount(3);
});

it('scopes /audit-logs to the viewer\'s branches and hides tenant-wide rows', function () {
    $owner = ($this->login)('owner');
    ($this->call)('PATCH', "/branches/{$this->main->id}", $owner, ['phone' => '+94112999999'])->assertOk();
    ($this->call)('PATCH', "/branches/{$this->kandy->id}", $owner, ['phone' => '+94812999999'])->assertOk();
    // A user edit has no branch, so it is a tenant-wide audit row.
    $cashier = ($this->in)(fn () => User::query()->where('email', ($this->email)('cashier'))->firstOrFail());
    ($this->call)('PATCH', "/users/{$cashier->id}", $owner, ['name' => 'Renamed Cashier'])->assertOk();

    $branchesSeenBy = fn (string $who, string $query = '') => collect(($this->call)('GET', "/audit-logs{$query}", ($this->login)($who))->assertOk()->json('data'))
        ->pluck('branch_id')->unique()->sort()->values()->all();

    expect($branchesSeenBy('owner'))->toContain(null, $this->main->id, $this->kandy->id);
    expect($branchesSeenBy('kandy.manager'))->toBe([$this->kandy->id]);
    // The branch filter cannot widen the scope.
    expect($branchesSeenBy('kandy.manager', "?branch_id={$this->main->id}"))->toBe([]);
    expect($branchesSeenBy('biz.manager'))->toEqualCanonicalizing([$this->main->id, $this->kandy->id]);
});
