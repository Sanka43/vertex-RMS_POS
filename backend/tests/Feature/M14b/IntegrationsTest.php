<?php

use App\Core\Authorization\PermissionCatalog;
use App\Core\Licensing\SubscriptionService;
use App\Modules\Integrations\ApiKeys;
use App\Modules\Integrations\DeliverWebhook;
use App\Modules\Integrations\IntegrationLog;
use App\Modules\Integrations\Notifier;
use App\Modules\Integrations\UrlGuard;
use App\Modules\Integrations\Webhooks;
use Carbon\CarbonImmutable;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\HandlerStack;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

require_once __DIR__.'/../M8/Setup.php';

/** docs/m14-spec.md "b. Tests": notifications, webhooks (signature, retries, replay, SSRF), API keys and quotas, integration health, M14a L1–L3. */
beforeEach(function () {
    m8Setup($this);
    // Fake DNS: *.example.test is public, internal.example.test resolves to a private address.
    app()->instance(UrlGuard::class, new UrlGuard(fn (string $host) => match ($host) {
        'internal.example.test' => ['10.0.0.5'], 'rebind.example.test' => ['93.184.216.34', '127.0.0.1'], 'nowhere.example.test' => [],
        default => ['93.184.216.34'],
    }));
    $this->hook = fn (array $extra = [], string $who = 'owner') => ($this->req)($who, 'POST', '/webhooks', $extra + [
        'name' => 'Accounting', 'url' => 'https://hooks.example.test/rms', 'events' => ['order.paid', 'reservation.confirmed']]);
    $this->db = fn (Closure $q) => ($this->in)(fn () => $q(DB::connection('tenant')));
    $this->pub = fn (string $key, string $uri) => $this->withHeaders(['X-Tenant' => $this->tenant->slug, 'Authorization' => 'Bearer '.$key])->getJson("/api/public/v1{$uri}");
    $this->userId = fn (string $who) => ($this->db)(fn ($db) => $db->table('users')->where('email', "{$who}@{$this->tenant->slug}.test")->value('id'));
});

it('keeps integrations tenant-wide: owner manages, branch managers and cashiers are refused', function () {
    $created = ($this->hook)()->assertCreated()->json('data');
    expect($created['secret'])->toStartWith('whsec_');

    ($this->req)('manager', 'POST', '/webhooks', ['name' => 'x', 'url' => 'https://a.example.test', 'events' => ['order.paid']])->assertForbidden();
    ($this->req)('manager', 'GET', '/integrations/health')->assertForbidden(); // integrations.view held only for a branch
    ($this->req)('cashier', 'GET', '/webhooks')->assertForbidden();
    ($this->req)('cashier', 'GET', '/api-keys')->assertForbidden();
    ($this->req)('cashier', 'GET', '/integrations/logs')->assertForbidden();

    // Secret shown once: not in the list, stored encrypted, never in the audit log.
    $list = ($this->req)('owner', 'GET', '/webhooks')->assertOk()->json('data');
    expect($list['endpoints'][0])->not->toHaveKey('secret')->and(json_encode($list))->not->toContain($created['secret']);
    $row = ($this->db)(fn ($db) => $db->table('webhook_endpoints')->first());
    expect($row->secret_encrypted)->not->toContain($created['secret'])->and(Crypt::decryptString($row->secret_encrypted))->toBe($created['secret'])
        ->and(($this->db)(fn ($db) => $db->table('audit_logs')->where('action', 'like', 'webhook.%')->pluck('new_values')->implode(' ')))->not->toContain('whsec_');

    $rot = ($this->req)('owner', 'POST', "/webhooks/{$created['id']}/rotate-secret")->assertOk()->json('data.secret');
    expect($rot)->not->toBe($created['secret']);
});

it('blocks webhook URLs that are not https or that resolve to private, loopback or link-local addresses', function () {
    foreach (['http://hooks.example.test/x', 'https://user:pw@hooks.example.test/x', 'https://127.0.0.1/x', 'https://10.1.2.3/x', 'https://169.254.169.254/latest',
        'https://[::1]/x', 'https://[::ffff:127.0.0.1]/x', 'https://[fe80::1]/x', 'https://100.64.0.1/x', 'https://internal.example.test/x',
        'https://rebind.example.test/x', 'https://nowhere.example.test/x', 'ftp://hooks.example.test'] as $url) {
        ($this->hook)(['url' => $url])->assertStatus(422)->assertJsonPath('error.code', 'unsafe_url');
    }
    ($this->hook)(['url' => 'https://93.184.216.34/ok'])->assertCreated();

    // Checked again at send time: a host that turns private later is not called.
    $id = ($this->hook)()->assertCreated()->json('data.id');
    ($this->db)(fn ($db) => $db->table('webhook_endpoints')->where('id', $id)->update(['url' => 'https://internal.example.test/x']));
    Http::fake();
    ($this->req)('owner', 'POST', "/webhooks/{$id}/test")->assertStatus(202);
    Http::assertNothingSent();
    expect(($this->db)(fn ($db) => $db->table('webhook_deliveries')->where('webhook_endpoint_id', $id)->value('last_error')))->toContain('public internet address');
});

it('signs deliveries with HMAC-SHA256 and sends only subscribed events', function () {
    $hook = ($this->hook)()->assertCreated()->json('data');
    Http::fake(['hooks.example.test/*' => Http::response('ok', 200)]);

    ($this->in)(fn () => DB::connection('tenant')->transaction(fn () => app(Webhooks::class)->emit('order.paid', ['order_id' => 'o-1', 'grand_total' => '100.00'])));
    ($this->in)(fn () => app(Webhooks::class)->emit('stock.low', ['x' => 1])); // not subscribed

    Http::assertSentCount(1);
    Http::assertSent(function (HttpRequest $r) use ($hook) {
        preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', $r->header('X-RMS-Signature')[0], $m);

        return $r->url() === 'https://hooks.example.test/rms' && $r->header('X-RMS-Event')[0] === 'order.paid'
            && hash_equals(hash_hmac('sha256', $m[1].'.'.$r->body(), $hook['secret']), $m[2])
            && json_decode($r->body(), true)['data']['grand_total'] === '100.00';
    });
    $d = ($this->req)('owner', 'GET', "/webhooks/{$hook['id']}/deliveries")->assertOk()->json('data.0');
    expect($d['status'])->toBe('succeeded')->and($d['attempts'])->toBe(1)->and($d['response_code'])->toBe(200);
    expect(($this->db)(fn ($db) => $db->table('integration_logs')->where('integration', 'webhook')->where('ok', true)->count()))->toBe(1);
});

it('retries 5 times with backoff, alerts owners after 3 failures in a row, and replays', function () {
    $hook = ($this->hook)()->assertCreated()->json('data');
    $up = false;
    Http::fake(['hooks.example.test/*' => function () use (&$up) {
        return $up ? Http::response('ok', 204) : Http::response('down', 503);
    }]);
    $this->travelTo(CarbonImmutable::now());

    ($this->req)('owner', 'POST', "/webhooks/{$hook['id']}/test")->assertStatus(202);
    Http::assertSentCount(5); // sync queue runs the delayed retries at once
    $d = ($this->req)('owner', 'GET', "/webhooks/{$hook['id']}/deliveries")->json('data.0');
    expect($d['status'])->toBe('failed')->and($d['attempts'])->toBe(5)->and($d['last_error'])->toBe('HTTP 503')->and($d['next_attempt_at'])->toBeNull();
    expect(Webhooks::BACKOFF)->toBe([30, 120, 600, 1800]);

    // One alert (not five) to the owner; health says failing.
    $owner = ($this->req)('owner', 'GET', '/notifications')->assertOk();
    expect(collect($owner->json('data'))->where('event', 'integration_failure'))->toHaveCount(1)->and($owner->json('meta.unread'))->toBeGreaterThanOrEqual(1);
    $health = collect(($this->req)('owner', 'GET', '/integrations/health')->assertOk()->json('data.integrations'))->firstWhere('target', $hook['id']);
    expect($health['status'])->toBe('failing')->and($health['consecutive_failures'])->toBe(5)->and($health['name'])->toBe('Accounting')->and($health['failures_24h'])->toBe(5);

    // Replay after the receiver is fixed: a new delivery, same event id; health resets.
    $up = true; // receiver fixed
    $replay = ($this->req)('owner', 'POST', "/webhooks/{$hook['id']}/deliveries/{$d['id']}/replay")->assertStatus(202)->json('data');
    expect($replay['replay_of'])->toBe($d['id'])->and($replay['payload']['id'])->toBe($d['payload']['id']);
    expect(($this->req)('owner', 'GET', "/webhooks/{$hook['id']}/deliveries?status=succeeded")->json('data.0.id'))->toBe($replay['id']);
    $health = collect(($this->req)('owner', 'GET', '/integrations/health')->json('data.integrations'))->firstWhere('target', $hook['id']);
    expect($health['status'])->toBe('ok')->and($health['alerted_at'])->toBeNull();
    // Logs hold no secret or payload.
    expect(($this->db)(fn ($db) => $db->table('integration_logs')->pluck('detail')->implode(' ')))->not->toContain('whsec_')->not->toContain('Test from RMS');
});

it('issues hashed API keys once, enforces read-only scopes, revoke and rotate', function () {
    $k = ($this->req)('owner', 'POST', '/api-keys', ['name' => 'BI tool', 'scopes' => ['orders.read', 'sales.read']])->assertCreated()->json('data');
    expect($k['key'])->toMatch('/^rms_[a-z0-9]{8}_[A-Za-z0-9]{40}$/')->and($k['prefix'])->toBe(substr($k['key'], 4, 8));
    expect(($this->db)(fn ($db) => $db->table('api_keys')->value('key_hash')))->toBe(ApiKeys::hash($k['key']))
        ->and(json_encode(($this->req)('owner', 'GET', '/api-keys')->json('data')))->not->toContain($k['key'])->not->toContain('key_hash');
    ($this->req)('owner', 'POST', '/api-keys', ['name' => 'x', 'scopes' => ['orders.write']])->assertStatus(422);
    ($this->req)('manager', 'POST', '/api-keys', ['name' => 'x', 'scopes' => ['orders.read']])->assertForbidden();

    [$order] = ($this->paid)([($this->teaLine)(2)]);
    $today = CarbonImmutable::now('Asia/Colombo')->toDateString();
    $list = ($this->pub)($k['key'], "/orders?from={$today}&to={$today}")->assertOk();
    expect($list->json('data.0.id'))->toBe($order['id'])->and($list->json('data.0.channel'))->toBe('pos')->and($list->json('data.0'))->not->toHaveKey('customer_phone')
        ->and($list->headers->get('X-RateLimit-Limit'))->toBe('10000')->and($list->headers->get('X-RateLimit-Remaining'))->toBe('9999');
    expect(($this->pub)($k['key'], "/orders/{$order['id']}")->assertOk()->json('data.lines.0.quantity'))->toBeString();
    $sales = ($this->pub)($k['key'], "/sales?from={$today}&to={$today}")->assertOk()->json('data.0');
    expect($sales['net_sales'])->toBe(($this->report)('manager', 'sales-summary', ['from' => $today, 'to' => $today])->json('data.totals.net_sales'));
    ($this->pub)($k['key'], "/menu?branch_id={$this->main->id}")->assertForbidden(); // no menu.read
    ($this->pub)($k['key'], '/orders?from=2025-01-01&to=2026-12-31')->assertStatus(422)->assertJsonPath('error.code', 'range_too_large');
    ($this->pub)('rms_aaaaaaaa_'.str_repeat('x', 40), "/orders?from={$today}&to={$today}")->assertUnauthorized();
    $this->getJson('/api/public/v1/orders', ['X-Tenant' => $this->tenant->slug])->assertUnauthorized();

    // Rotate: old key stops, new key works with the same scopes. Revoke: 401.
    $new = ($this->req)('owner', 'POST', "/api-keys/{$k['id']}/rotate")->assertCreated()->json('data');
    ($this->pub)($k['key'], "/sales?from={$today}&to={$today}")->assertUnauthorized();
    expect($new['scopes'])->toBe(['orders.read', 'sales.read']);
    ($this->pub)($new['key'], "/sales?from={$today}&to={$today}")->assertOk();
    ($this->req)('owner', 'POST', "/api-keys/{$new['id']}/revoke")->assertOk()->assertJsonPath('data.status', 'revoked');
    ($this->pub)($new['key'], "/sales?from={$today}&to={$today}")->assertUnauthorized();
});

it('limits public API calls to 60 a minute and the plan quota a day (Starter 1,000)', function () {
    $key = ($this->req)('owner', 'POST', '/api-keys', ['name' => 'Menu', 'scopes' => ['menu.read']])->assertCreated()->json('data');
    $uri = "/menu?branch_id={$this->main->id}";
    $minute = 'pubapi-min:'.$this->tenant->id.':'.$key['id'];
    RateLimiter::increment($minute, 60, 59);
    ($this->pub)($key['key'], $uri)->assertOk()->assertJsonPath('data.branch.id', $this->main->id);
    ($this->pub)($key['key'], $uri)->assertStatus(429)->assertHeader('Retry-After');
    RateLimiter::clear($minute);

    app(SubscriptionService::class)->subscribe($this->tenant, 'starter');
    expect(ApiKeys::dailyLimit($this->tenant))->toBe(1000);
    $day = 'pubapi-day:'.$this->tenant->id.':'.now('UTC')->format('Ymd');
    RateLimiter::increment($day, 86400, 1000);
    ($this->pub)($key['key'], $uri)->assertStatus(429)->assertJsonPath('message', 'Daily API quota reached.');
    expect(($this->db)(fn ($db) => $db->table('integration_logs')->where('integration', 'public_api')->where('action', 'quota')->count()))->toBe(1);
});

it('notifies by event, branch permission and per-user preference, with per-user read state', function () {
    // A real hook: confirming a reservation at MAIN.
    $r = ($this->req)('cashier', 'POST', "{$this->b}/reservations", ['guest_name' => 'Nimal', 'guest_phone' => '0771234567', 'party_size' => 2,
        'starts_at' => CarbonImmutable::now('Asia/Colombo')->addHours(3)->toIso8601String()])->assertCreated()->json('data');
    // Manager: email and SMS on for this event.
    ($this->req)('manager', 'PUT', '/notification-preferences', ['preferences' => [['event' => 'reservation_confirmed', 'in_app' => true, 'email' => true, 'sms' => true]]])
        ->assertOk();
    ($this->db)(fn ($db) => $db->table('users')->where('id', ($this->userId)('manager'))->update(['phone' => '0771234567']));
    // Cashier turns in-app off for it.
    ($this->req)('cashier', 'PUT', '/notification-preferences', ['preferences' => [['event' => 'reservation_confirmed', 'in_app' => false, 'email' => false, 'sms' => false]]])->assertOk();
    ($this->req)('cashier', 'POST', "{$this->b}/reservations/{$r['id']}/status", ['status' => 'confirmed'])->assertOk();

    $mine = ($this->req)('manager', 'GET', '/notifications')->assertOk();
    expect($mine->json('data.0.event'))->toBe('reservation_confirmed')->and($mine->json('meta.unread'))->toBe(1)
        ->and(json_encode($mine->json('data')))->not->toContain('Nimal')->not->toContain('0771234567');
    expect(($this->req)('cashier', 'GET', '/notifications')->json('data'))->toBe([]); // in-app off
    expect(($this->req)('kandy.manager', 'GET', '/notifications')->json('data'))->toBe([]); // other branch
    expect(($this->req)('owner', 'GET', '/notifications')->json('meta.unread'))->toBe(1);
    // Email via Laravel mail, SMS via the log driver (number masked, nothing sent).
    $logs = ($this->db)(fn ($db) => $db->table('integration_logs')->whereIn('integration', ['email', 'sms'])->get());
    expect($logs->pluck('integration')->sort()->values()->all())->toBe(['email', 'sms'])->and($logs->firstWhere('integration', 'sms')->detail)->toContain('***567')
        ->and($logs->firstWhere('integration', 'sms')->detail)->not->toContain('0771234567');

    // Read state is per user.
    ($this->req)('manager', 'POST', '/notifications/'.$mine->json('data.0.id').'/read')->assertOk();
    ($this->req)('owner', 'POST', '/notifications/'.$mine->json('data.0.id').'/read')->assertNotFound();
    expect(($this->req)('manager', 'GET', '/notifications')->json('meta.unread'))->toBe(0)
        ->and(($this->req)('owner', 'GET', '/notifications')->json('meta.unread'))->toBe(1);
    expect(($this->req)('owner', 'POST', '/notifications/read-all')->assertOk()->json('data.marked'))->toBe(1);

    // Others' preferences need a tenant-wide notifications.manage.
    $cashierId = ($this->userId)('cashier');
    ($this->req)('manager', 'GET', "/users/{$cashierId}/notification-preferences")->assertForbidden();
    $p = ($this->req)('owner', 'GET', "/users/{$cashierId}/notification-preferences")->assertOk()->json('data.preferences');
    expect(collect($p)->firstWhere('event', 'reservation_confirmed')['in_app'])->toBeFalse()->and($p)->toHaveCount(6);
});

it('sends low stock to branch inventory viewers and alerts a failing email channel in-app only', function () {
    ($this->in)(fn () => app(Notifier::class)->event('low_stock', 'Low stock: Milk', 'Milk is low', ['inventory_item_id' => 'x'], $this->main->id));
    expect(collect(($this->req)('manager', 'GET', '/notifications')->json('data'))->pluck('event')->all())->toBe(['low_stock']);

    // An alert through a failing email channel stays in-app only (no loop).
    ($this->req)('owner', 'PUT', '/notification-preferences', ['preferences' => [['event' => 'integration_failure', 'in_app' => true, 'email' => true, 'sms' => false]]])->assertOk();
    ($this->in)(function () {
        foreach (range(1, 4) as $i) {
            IntegrationLog::record('email', 'mail', 'notification', false, 'TransportException');
        }
    });
    expect(($this->db)(fn ($db) => $db->table('integration_logs')->where('integration', 'email')->count()))->toBe(4)
        ->and(collect(($this->req)('owner', 'GET', '/notifications')->json('data'))->where('event', 'integration_failure'))->toHaveCount(1);
});

it('fixes Aegis M14a L1–L3: estimates lookback within 366 days, estimates CSV refused, consolidated cached 30 s', function () {
    ($this->req)('manager', 'GET', '/reports/estimates?format=csv')->assertStatus(422)->assertJsonPath('error.code', 'csv_not_supported');

    $to = CarbonImmutable::now('Asia/Colombo')->startOfDay();
    $res = ($this->report)('manager', 'estimates', ['from' => $to->subDays(365)->toDateString(), 'to' => $to->toDateString()])->assertOk();
    expect($res->json('data.forecast.estimate'))->toBeTrue();

    $first = ($this->req)('owner', 'GET', '/dashboard/consolidated')->assertOk()->json('data.today.orders');
    ($this->paid)([($this->teaLine)(1)]);
    expect(($this->req)('owner', 'GET', '/dashboard/consolidated')->json('data.today.orders'))->toBe($first); // cached
    $this->travel(31)->seconds();
    expect(($this->req)('owner', 'GET', '/dashboard/consolidated')->json('data.today.orders'))->toBe($first + 1);
});

it('builds webhook request options that real Guzzle + curl accept (https only, pinned IP)', function () {
    $opts = DeliverWebhook::requestOptions(['host' => 'hooks.example.test', 'port' => 1, 'ip' => '127.0.0.1']);
    $client = new Client(['handler' => HandlerStack::create(new CurlHandler)]);

    // Pinned to 127.0.0.1:1, nothing listens: a connect error proves Guzzle accepted the options (no InvalidArgumentException).
    expect(fn () => $client->post('https://hooks.example.test:1/rms', $opts + ['body' => '{}']))
        ->toThrow(ConnectException::class);
    // http is refused by the protocols option before any connection.
    expect(fn () => $client->post('http://hooks.example.test:1/rms', $opts))
        ->toThrow(RequestException::class, 'protocol');
});

it('keeps integration codes off the Manager role, revoking them from existing tenants on sync', function () {
    $codes = ['integrations.view', 'integrations.manage', 'apikeys.manage'];
    $count = fn () => ($this->db)(fn ($db) => $db->table('role_permissions as rp')->join('roles as r', 'r.id', '=', 'rp.role_id')
        ->join('permissions as p', 'p.id', '=', 'rp.permission_id')->where('r.name', 'Manager')->whereIn('p.permission_code', $codes)->count());
    expect($count())->toBe(0);
    ($this->db)(function ($db) {
        $role = $db->table('roles')->where('name', 'Manager')->value('id');
        $perm = $db->table('permissions')->where('permission_code', 'integrations.view')->value('id');
        $db->table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $perm]);
        app(PermissionCatalog::class)->sync($db);
    });
    expect($count())->toBe(0);
});
