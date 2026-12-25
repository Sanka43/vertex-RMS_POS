<?php

use App\Core\Licensing\Entitlements;
use App\Core\Tenant\Tenant;
use App\Modules\Menu\MenuItem;
use Illuminate\Support\Str;

require_once __DIR__.'/../../Feature/M8/Setup.php';

/** M13c review (docs/m13-security-review.md §M13c): kiosk licence gate, token rotation, disable, price tampering. */
beforeEach(function () {
    m8Setup($this);
    $this->origin = rtrim((string) config('app.url'), '/');
    ($this->in)(fn () => MenuItem::query()->whereKey($this->ids['teaItem'])->first()->forceFill(['channels' => ['pos', 'kiosk']])->save());
    $this->dev = function (?string $token, string $method, string $uri, array $body = []) {
        app('auth')->forgetGuards();
        $h = ['X-Tenant' => $this->tenant->slug] + ($token === null ? [] : ['X-Kiosk-Token' => $token]) + ($method === 'GET' ? [] : ['Origin' => $this->origin]);

        return $this->json($method, "/api/public/kiosk{$uri}", $body, $h);
    };
    $k = ($this->req)('manager', 'POST', "{$this->b}/kiosks", ['kiosk_code' => 'S1', 'name' => 'Sec'])->assertCreated()->json('data');
    $this->kid = $k['id'];
    $this->token = ($this->req)('manager', 'POST', "{$this->b}/kiosks/{$k['id']}/pair")->assertOk()->json('data.device_token');
    $this->body = ['dining' => 'takeaway', 'lines' => [['menu_item_id' => $this->ids['teaItem'], 'variant_id' => $this->ids['tea'], 'qty' => 1,
        'price' => '0.01', 'unit_price' => '0.01']], 'grand_total' => '0.01', 'idempotency_key' => Str::random(24)];
});

it('answers 423 kiosk_not_licensed when the tenant plan has no kiosk module', function () {
    $real = app(Entitlements::class);
    $this->app->instance(Entitlements::class, new class($real) extends Entitlements
    {
        public function __construct(private Entitlements $inner) {}

        public function allows(Tenant $tenant, string $module): bool
        {
            return $module !== 'kiosk' && $this->inner->allows($tenant, $module);
        }
    });
    ($this->dev)($this->token, 'GET', '/menu')->assertStatus(423)->assertJsonPath('error.code', 'kiosk_not_licensed');
    ($this->dev)($this->token, 'POST', '/orders', $this->body)->assertStatus(423);
});

it('re-pair revokes the old token and disabling cuts the device off', function () {
    ($this->dev)($this->token, 'GET', '/menu')->assertOk();
    $new = ($this->req)('manager', 'POST', "{$this->b}/kiosks/{$this->kid}/pair")->assertOk()->json('data.device_token');
    ($this->dev)($this->token, 'GET', '/menu')->assertUnauthorized();
    ($this->dev)($new, 'GET', '/menu')->assertOk();
    ($this->req)('manager', 'PATCH', "{$this->b}/kiosks/{$this->kid}", ['status' => 'disabled'])->assertOk();
    ($this->dev)($new, 'GET', '/menu')->assertUnauthorized();
});

it('ignores client prices and totals on quote and place', function () {
    $q = ($this->dev)($this->token, 'POST', '/quote', $this->body)->assertOk()->json('data.totals.grand_total');
    expect($q)->not->toBe('0.01');
    $p = ($this->dev)($this->token, 'POST', '/orders', $this->body)->assertCreated()->json('data.totals.grand_total');
    expect($p)->toBe($q);
});
