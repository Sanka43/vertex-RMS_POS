<?php

use App\Modules\Integrations\UrlGuard;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

require_once __DIR__.'/../M8/Setup.php';

/** M14b QA edges (docs/m14-spec.md "### b. API", "### b. Decisions"). */
beforeEach(function () {
    m8Setup($this);
    app()->instance(UrlGuard::class, new UrlGuard(fn (string $host) => ['93.184.216.34']));
    $this->db = fn (Closure $q) => ($this->in)(fn () => $q(DB::connection('tenant')));
    $this->uid = fn (string $who) => ($this->db)(fn ($db) => $db->table('users')->where('email', "{$who}@{$this->tenant->slug}.test")->value('id'));
});

it('read-all marks every unread notification of the caller only, then marks none', function () {
    foreach (range(1, 3) as $i) {
        $r = ($this->req)('cashier', 'POST', "{$this->b}/reservations", ['guest_name' => "G{$i}", 'party_size' => 2,
            'starts_at' => CarbonImmutable::now('Asia/Colombo')->addHours(3 + $i)->toIso8601String()])->assertCreated()->json('data');
        ($this->req)('cashier', 'POST', "{$this->b}/reservations/{$r['id']}/status", ['status' => 'confirmed'])->assertOk();
    }
    expect(($this->req)('manager', 'GET', '/notifications')->json('meta.unread'))->toBe(3);
    expect(($this->req)('manager', 'POST', '/notifications/read-all')->assertOk()->json('data.marked'))->toBe(3);
    expect(($this->req)('manager', 'GET', '/notifications')->json('meta.unread'))->toBe(0);
    expect(($this->req)('manager', 'POST', '/notifications/read-all')->json('data.marked'))->toBe(0);
    expect(($this->req)('owner', 'GET', '/notifications')->json('meta.unread'))->toBe(3); // owner untouched
});

it('a tenant-wide integrations.view holder reads logs, health and deliveries but cannot manage', function () {
    $hook = ($this->req)('owner', 'POST', '/webhooks', ['name' => 'A', 'url' => 'https://hooks.example.test/x', 'events' => ['order.paid']])->assertCreated()->json('data');
    ($this->db)(function ($db) {
        $db->table('user_roles')->where('user_id', ($this->uid)('manager'))->update(['branch_id' => null, 'business_id' => null]);
        $role = $db->table('user_roles')->where('user_id', ($this->uid)('manager'))->value('role_id');
        $manage = $db->table('permissions')->whereIn('permission_code', ['integrations.manage', 'apikeys.manage'])->pluck('id');
        $db->table('role_permissions')->where('role_id', $role)->whereIn('permission_id', $manage)->delete();
        $view = $db->table('permissions')->where('permission_code', 'integrations.view')->value('id');
        if (! $db->table('role_permissions')->where('role_id', $role)->where('permission_id', $view)->exists()) {
            $db->table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $view]);
        }
    });
    Cache::flush();
    app('auth')->forgetGuards();
    ($this->req)('manager', 'GET', '/integrations/health')->assertOk();
    ($this->req)('manager', 'GET', '/integrations/logs')->assertOk();
    ($this->req)('manager', 'GET', "/webhooks/{$hook['id']}/deliveries")->assertOk();
    ($this->req)('manager', 'GET', '/webhooks')->assertForbidden();
    ($this->req)('manager', 'POST', '/webhooks', ['name' => 'B', 'url' => 'https://hooks.example.test/y', 'events' => ['order.paid']])->assertForbidden();
    ($this->req)('manager', 'POST', "/webhooks/{$hook['id']}/test")->assertForbidden();
    ($this->req)('manager', 'POST', '/api-keys', ['name' => 'K', 'scopes' => ['menu.read']])->assertForbidden();
});

it('a test ping to a disabled webhook is refused with 409 and sends nothing', function () {
    Http::fake();
    $hook = ($this->req)('owner', 'POST', '/webhooks', ['name' => 'A', 'url' => 'https://hooks.example.test/x', 'events' => ['order.paid'], 'is_active' => false])->assertCreated()->json('data');
    ($this->req)('owner', 'POST', "/webhooks/{$hook['id']}/test")->assertStatus(409);
    Http::assertNothingSent();
});
