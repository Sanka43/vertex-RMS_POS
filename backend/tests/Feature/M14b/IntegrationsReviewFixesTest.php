<?php

use App\Core\Licensing\SubscriptionService;
use App\Modules\Integrations\DeliverWebhook;
use App\Modules\Integrations\UrlGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

require_once __DIR__.'/../M8/Setup.php';

/** docs/m14b-security-review.md M1, L1–L3. */
beforeEach(function () {
    m8Setup($this);
    $this->db = fn (Closure $q) => ($this->in)(fn () => $q(DB::connection('tenant')));
    $this->pub = fn (string $key, string $uri) => $this->withHeaders(['X-Tenant' => $this->tenant->slug, 'Authorization' => 'Bearer '.$key])->getJson("/api/public/v1{$uri}");
    $this->health = fn () => ($this->db)(fn ($db) => $db->table('integration_health')->where('integration', 'public_api')->get());
    $this->alerts = fn () => collect(($this->req)('owner', 'GET', '/notifications')->assertOk()->json('data'))->where('event', 'integration_failure')->count();
});

it('M1: anonymous 401s add no log rows, no health failures and no owner alert', function () {
    $uri = "/menu?branch_id={$this->main->id}";
    foreach (range(1, 5) as $i) {
        ($this->pub)('rms_aaaaaaaa_'.str_repeat((string) $i, 40), $uri)->assertUnauthorized();
        app('auth')->forgetGuards();
    }
    $this->getJson('/api/public/v1/menu', ['X-Tenant' => $this->tenant->slug])->assertUnauthorized();
    expect(($this->db)(fn ($db) => $db->table('integration_logs')->where('integration', 'public_api')->count()))->toBe(0)
        ->and(($this->alerts)())->toBe(0)
        ->and(($this->health)()->sum('consecutive_failures'))->toBe(0);
});

it('M1: failures by a valid key still count and alert after 3 in a row', function () {
    app(SubscriptionService::class)->subscribe($this->tenant, 'starter');
    $key = ($this->req)('owner', 'POST', '/api-keys', ['name' => 'Menu', 'scopes' => ['menu.read']])->assertCreated()->json('data');
    RateLimiter::increment('pubapi-day:'.$this->tenant->id.':'.now('UTC')->format('Ymd'), 86400, 1000);
    foreach (range(1, 3) as $i) {
        ($this->pub)($key['key'], "/menu?branch_id={$this->main->id}")->assertStatus(429);
        app('auth')->forgetGuards();
    }
    expect(($this->alerts)())->toBe(1)->and(($this->health)()->first()->consecutive_failures)->toBe(3)
        ->and(($this->db)(fn ($db) => $db->table('integration_logs')->where('integration', 'public_api')->where('ok', false)->count()))->toBe(3);
});

it('L3: two keys of one tenant share the daily quota', function () {
    app(SubscriptionService::class)->subscribe($this->tenant, 'starter');
    $a = ($this->req)('owner', 'POST', '/api-keys', ['name' => 'A', 'scopes' => ['menu.read']])->assertCreated()->json('data');
    $b = ($this->req)('owner', 'POST', '/api-keys', ['name' => 'B', 'scopes' => ['menu.read']])->assertCreated()->json('data');
    $uri = "/menu?branch_id={$this->main->id}";
    RateLimiter::increment('pubapi-day:'.$this->tenant->id.':'.now('UTC')->format('Ymd'), 86400, 998);
    ($this->pub)($a['key'], $uri)->assertOk()->assertHeader('X-RateLimit-Remaining', '1');
    app('auth')->forgetGuards();
    ($this->pub)($b['key'], $uri)->assertOk()->assertHeader('X-RateLimit-Remaining', '0');
    app('auth')->forgetGuards();
    ($this->pub)($b['key'], $uri)->assertStatus(429)->assertJsonPath('message', 'Daily API quota reached.');
    app('auth')->forgetGuards();
    ($this->pub)($a['key'], $uri)->assertStatus(429);
});

it('L1: blocks IPv6 ranges that can carry an internal IPv4', function (string $ip) {
    expect(UrlGuard::isPublic($ip))->toBeFalse();
})->with(['2002:0a00:0001::1', '2002:7f00:0001::', '2001:0000:4136:e378:8000:63bf:3fff:fdd2', '::10.0.0.1', '::127.0.0.1', '::ffff:10.0.0.1', '::ffff:127.0.0.1']);

it('L1: still allows ordinary public addresses', function () {
    expect(UrlGuard::isPublic('93.184.216.34'))->toBeTrue()->and(UrlGuard::isPublic('2606:2800:220:1:248:1893:25c8:1946'))->toBeTrue();
});

it('L2: pins IPv6 addresses in brackets and IPv4 without', function () {
    $v6 = DeliverWebhook::requestOptions(['host' => 'hooks.example.test', 'port' => 443, 'ip' => '2606:2800:220:1::1']);
    $v4 = DeliverWebhook::requestOptions(['host' => 'hooks.example.test', 'port' => 443, 'ip' => '93.184.216.34']);
    expect($v6['curl'][CURLOPT_RESOLVE])->toBe(['hooks.example.test:443:[2606:2800:220:1::1]'])
        ->and($v4['curl'][CURLOPT_RESOLVE])->toBe(['hooks.example.test:443:93.184.216.34']);
});
