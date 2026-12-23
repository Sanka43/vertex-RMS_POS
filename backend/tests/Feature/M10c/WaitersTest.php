<?php

use App\Core\Authorization\PermissionCatalog;
use App\Modules\Users\User;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../M4/Setup.php';

/** M10c c1 follow-ups: the waiters list and the permission sync for existing tenants. */
beforeEach(function () {
    m4Setup($this);
    $this->uid = fn (string $who) => ($this->in)(fn () => User::query()->where('email', "{$who}@{$this->tenant->slug}.test")->value('id'));
});

it('lists active waiters of the branch to a cashier, who still cannot assign', function () {
    $list = ($this->req)('cashier', 'GET', "/branches/{$this->main->id}/waiters")->assertOk()->json('data');
    $ids = array_column($list, 'id');
    expect($ids)->toContain(($this->uid)('cashier'), ($this->uid)('manager'), ($this->uid)('owner'))
        ->not->toContain(($this->uid)('kandy.manager'))
        ->and(array_keys($list[0]))->toBe(['id', 'name']);

    ($this->in)(fn () => User::query()->whereKey(($this->uid)('manager'))->update(['status' => 'disabled']));
    expect(array_column(($this->req)('cashier', 'GET', "/branches/{$this->main->id}/waiters")->json('data'), 'id'))->not->toContain(($this->uid)('manager'));

    $o = ($this->req)('cashier', 'POST', "/branches/{$this->main->id}/orders", ['order_type' => 'takeaway'])->assertCreated()->json('data');
    ($this->req)('cashier', 'PATCH', "/branches/{$this->main->id}/orders/{$o['id']}/assign", ['version' => $o['version'], 'assigned_user_id' => null])->assertStatus(403);
});

it('refuses the waiters list of another branch', function () {
    ($this->req)('kandy.manager', 'GET', "/branches/{$this->main->id}/waiters")->assertStatus(403);
    ($this->req)('cashier', 'GET', "/branches/{$this->kandy->id}/waiters")->assertStatus(403);
});

it('adds new catalog permissions to existing role grants on migrate, idempotently', function () {
    $count = fn () => ($this->in)(fn () => DB::connection('tenant')->table('role_permissions as rp')
        ->join('roles as r', 'r.id', '=', 'rp.role_id')->join('permissions as p', 'p.id', '=', 'rp.permission_id')
        ->where('p.permission_code', 'pos.order.assign')->whereIn('r.name', ['Manager', PermissionCatalog::OWNER])->count());
    $total = fn () => ($this->in)(fn () => DB::connection('tenant')->table('role_permissions')->count());
    // An existing tenant from before M10c: the grant is missing.
    ($this->in)(fn () => DB::connection('tenant')->table('role_permissions')
        ->whereIn('permission_id', DB::connection('tenant')->table('permissions')->where('permission_code', 'pos.order.assign')->select('id'))->delete());
    expect($count())->toBe(0);

    expect(Artisan::call('rms:tenant:migrate', ['slug' => $this->tenant->slug]))->toBe(0);
    $after = $total();
    expect($count())->toBe(2);
    expect(Artisan::call('rms:tenant:migrate', ['slug' => $this->tenant->slug]))->toBe(0);
    expect($total())->toBe($after)->and($count())->toBe(2);
});
