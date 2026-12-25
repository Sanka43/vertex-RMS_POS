<?php

use App\Modules\Menu\MenuItem;
use App\Modules\Tables\DiningTable;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/../M8/Setup.php';

/** M13b online ordering (docs/m13-spec.md §b, decisions 1–9). */
beforeEach(function () {
    m8Setup($this);
    $this->o = $this->b.'/online';
    $this->origin = rtrim((string) config('app.url'), '/');
    // Kottu and tea opt in to the online channel.
    ($this->in)(fn () => MenuItem::query()->whereIn('id', [$this->ids['kottuItem'], $this->ids['teaItem']])->get()
        ->each(fn ($i) => $i->forceFill(['channels' => ['pos', 'qr', 'online']])->save()));
    $this->setup = function (array $extra = []) {
        ($this->req)('manager', 'PUT', "{$this->o}/settings", $extra + ['public_slug' => 'main-cafe', 'enabled' => true, 'delivery_enabled' => true,
            'minimum_order' => '0'])->assertOk();

        return ($this->req)('manager', 'POST', "{$this->o}/zones", ['name' => 'Colombo 3', 'delivery_fee' => '250.00', 'boundary_description' => 'Kollupitiya'])
            ->assertCreated()->json('data');
    };
    $this->pub = function (string $method, string $uri, array $body = [], string $ip = '10.1.0.1'): TestResponse {
        app('auth')->forgetGuards();
        $h = ['X-Tenant' => $this->tenant->slug] + ($method === 'GET' ? [] : ['Origin' => $this->origin]);

        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->json($method, "/api/public/online{$uri}", $body, $h);
    };
    $this->line = fn (int $qty = 1) => ['menu_item_id' => $this->ids['teaItem'], 'variant_id' => $this->ids['tea'], 'qty' => $qty];
    $this->place = fn (array $extra = [], string $ip = '10.1.0.1') => ($this->pub)('POST', '/main-cafe/orders', $extra + [
        'fulfilment' => 'pickup', 'name' => 'Kamal Perera', 'phone' => '077 123 4567', 'lines' => [($this->line)(2)],
        'idempotency_key' => Str::random(20)], $ip);
});

it('manages settings and zones with permissions and branch scope', function () {
    ($this->req)('manager', 'GET', "{$this->o}/settings")->assertOk()->assertJsonPath('data.configured', false);
    ($this->req)('manager', 'PUT', "{$this->o}/settings", ['enabled' => true])->assertUnprocessable(); // slug required first time
    ($this->req)('manager', 'PUT', "{$this->o}/settings", ['public_slug' => 'Bad Slug'])->assertUnprocessable();
    ($this->req)('cashier', 'PUT', "{$this->o}/settings", ['public_slug' => 'main-cafe'])->assertForbidden();
    ($this->req)('kandy.manager', 'GET', "{$this->o}/settings")->assertForbidden();
    $zone = ($this->setup)();
    ($this->req)('manager', 'GET', "{$this->o}/settings")->assertOk()->assertJsonPath('data.public_slug', 'main-cafe')
        ->assertJsonPath('data.open', true)->assertJsonPath('data.minimum_order', '0.00');
    // Another branch cannot take the slug.
    ($this->req)('owner', 'PUT', "/branches/{$this->kandy->id}/online/settings", ['public_slug' => 'main-cafe'])->assertUnprocessable();

    ($this->req)('manager', 'POST', "{$this->o}/zones", ['name' => 'colombo 3', 'delivery_fee' => '100'])->assertUnprocessable(); // active name taken
    ($this->req)('manager', 'PATCH', "{$this->o}/zones/{$zone['id']}", ['status' => 'archived'])->assertOk()->assertJsonPath('data.status', 'archived');
    ($this->req)('manager', 'POST', "{$this->o}/zones", ['name' => 'Colombo 3', 'delivery_fee' => '300', 'minimum_order' => '1000'])->assertCreated()
        ->assertJsonPath('data.minimum_order', '1000.00');
    expect(($this->req)('manager', 'GET', "{$this->o}/zones")->json('data'))->toHaveCount(2);
    expect(($this->req)('manager', 'GET', "{$this->o}/zones?status=active")->json('data'))->toHaveCount(1);
});

it('serves the public store with only online items and refuses unknown or disabled stores', function () {
    ($this->setup)();
    $store = ($this->pub)('GET', '/main-cafe')->assertOk()->assertJsonPath('data.open', true)->assertJsonPath('data.zones.0.delivery_fee', '250.00')
        ->assertHeader('Cache-Control', 'no-store, private');
    $items = collect($store->json('data.categories'))->flatMap(fn ($c) => array_column($c['items'], 'id'))->all();
    expect($items)->toContain($this->ids['teaItem'])->toContain($this->ids['kottuItem'])->toHaveCount(2);
    ($this->pub)('GET', '/nope')->assertNotFound()->assertJsonPath('error.code', 'online_store_not_found');
    ($this->req)('manager', 'PUT', "{$this->o}/settings", ['enabled' => false])->assertOk();
    ($this->pub)('GET', '/main-cafe')->assertNotFound();
    // Writes need Origin and JSON (the QR guard).
    app('auth')->forgetGuards();
    $this->withHeaders(['X-Tenant' => $this->tenant->slug])->postJson('/api/public/online/main-cafe/quote', [])->assertForbidden();
});

it('quotes on the server and enforces the refusals', function () {
    $zone = ($this->setup)();
    $q = ($this->pub)('POST', '/main-cafe/quote', ['fulfilment' => 'delivery', 'zone_id' => $zone['id'], 'lines' => [($this->line)(2) + ['price' => '1.00']]])
        ->assertOk()->assertJsonPath('data.totals.delivery_fee', '250.00');
    expect((float) $q->json('data.totals.subtotal'))->toBeGreaterThan(2.0); // client price ignored
    expect(($this->in)(fn () => DB::connection('tenant')->table('orders')->where('order_type', 'delivery')->count()))->toBe(0); // quote rolls back

    ($this->pub)('POST', '/main-cafe/quote', ['fulfilment' => 'delivery', 'lines' => [($this->line)()]])->assertUnprocessable();
    ($this->req)('manager', 'PUT', "{$this->o}/settings", ['minimum_order' => '99999'])->assertOk();
    ($this->pub)('POST', '/main-cafe/quote', ['fulfilment' => 'pickup', 'lines' => [($this->line)()]])->assertUnprocessable()
        ->assertJsonPath('error.code', 'online_below_minimum')->assertJsonPath('error.details.minimum', '99999.00');
    ($this->req)('manager', 'PUT', "{$this->o}/settings", ['minimum_order' => '0', 'pickup_enabled' => false])->assertOk();
    ($this->pub)('POST', '/main-cafe/quote', ['fulfilment' => 'pickup', 'lines' => [($this->line)()]])->assertJsonPath('error.code', 'online_pickup_disabled');
    ($this->req)('manager', 'PATCH', "{$this->o}/zones/{$zone['id']}", ['status' => 'archived'])->assertOk();
    ($this->pub)('POST', '/main-cafe/quote', ['fulfilment' => 'delivery', 'zone_id' => $zone['id'], 'lines' => [($this->line)()]])
        ->assertJsonPath('error.code', 'online_zone_inactive');
    ($this->req)('manager', 'PUT', "{$this->o}/settings", ['accepting_orders' => false])->assertOk();
    ($this->pub)('POST', '/main-cafe/quote', ['fulfilment' => 'delivery', 'zone_id' => $zone['id'], 'lines' => [($this->line)()]])
        ->assertStatus(423)->assertJsonPath('error.code', 'online_store_closed');
    ($this->pub)('GET', '/main-cafe')->assertOk()->assertJsonPath('data.open', false);
});

it('refuses items that are not on the online channel or unavailable', function () {
    ($this->setup)();
    ($this->in)(fn () => MenuItem::query()->find($this->ids['teaItem'])->forceFill(['channels' => ['pos']])->save());
    ($this->pub)('POST', '/main-cafe/quote', ['fulfilment' => 'pickup', 'lines' => [($this->line)()]])->assertUnprocessable()
        ->assertJsonPath('error.code', 'item_not_on_channel');
    ($this->pub)('POST', '/main-cafe/quote', ['fulfilment' => 'pickup', 'lines' => [['menu_item_id' => (string) Str::uuid(), 'qty' => 1]]])
        ->assertJsonPath('error.code', 'online_item_unavailable');
});

it('places an idempotent order, validates the phone and honeypot, and tracks by token', function () {
    $zone = ($this->setup)();
    ($this->place)(['phone' => '12'])->assertUnprocessable()->assertJsonPath('error.code', 'phone_invalid');
    ($this->place)(['website' => 'http://spam'])->assertUnprocessable()->assertJsonPath('error.code', 'online_refused');

    $key = Str::random(20);
    $first = ($this->place)(['idempotency_key' => $key, 'fulfilment' => 'delivery', 'zone_id' => $zone['id'], 'address' => '12 Galle Rd'])
        ->assertCreated()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.totals.delivery_fee', '250.00')->json('data');
    $again = ($this->place)(['idempotency_key' => $key, 'fulfilment' => 'delivery', 'zone_id' => $zone['id'], 'address' => '12 Galle Rd'])->json('data');
    expect($again['order_number'])->toBe($first['order_number'])->and($again['tracking_token'])->toBe($first['tracking_token']);

    $order = ($this->in)(fn () => DB::connection('tenant')->table('orders')->where('order_number', $first['order_number'])->first());
    expect($order->order_type)->toBe('delivery')->and($order->customer_phone)->toBe('+94771234567')->and($order->opened_by)->toBeNull()
        ->and($order->status)->toBe('open')->and($order->delivery_address)->toBe('12 Galle Rd');
    expect(($this->in)(fn () => DB::connection('tenant')->table('order_lines')->where('order_id', $order->id)->where('source', 'online')->count()))->toBe(1);

    $t = ($this->pub)('GET', '/track/'.$first['tracking_token'])->assertOk()->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.first_name', 'Kamal')->json('data');
    expect($t)->not->toHaveKey('customer_phone')->not->toHaveKey('delivery_address');
    ($this->pub)('GET', '/track/wrongtoken')->assertNotFound();
});

it('runs the status flow, sends to the kitchen on accept, logs events and assigns a rider', function () {
    $zone = ($this->setup)();
    $kottu = ['menu_item_id' => $this->ids['kottuItem'], 'variant_id' => $this->ids['kottu'], 'modifier_ids' => [$this->ids['mild']], 'qty' => 1];
    $placed = ($this->place)(['fulfilment' => 'delivery', 'zone_id' => $zone['id'], 'address' => '12 Galle Rd', 'lines' => [$kottu]])->assertCreated()->json('data');
    $queue = ($this->req)('cashier', 'GET', "{$this->o}/orders")->assertOk()->assertJsonPath('meta.poll_seconds', 20)->json('data');
    expect($queue)->toHaveCount(1);
    $id = $queue[0]['id'];
    expect($queue[0]['next'])->toBe(['accepted', 'rejected', 'cancelled']);
    ($this->req)('kandy.manager', 'GET', "{$this->o}/orders")->assertForbidden();

    $st = fn (string $to, array $extra = []) => ($this->req)('cashier', 'POST', "{$this->o}/orders/{$id}/status", ['status' => $to] + $extra);
    $st('ready')->assertStatus(409)->assertJsonPath('error.code', 'online_invalid_transition');
    $st('accepted')->assertOk()->assertJsonPath('data.online_status', 'accepted');
    expect(($this->in)(fn () => DB::connection('tenant')->table('kitchen_tickets')->where('order_id', $queue[0]['order_id'])->count()))->toBeGreaterThan(0);
    expect(($this->pub)('GET', '/track/'.$placed['tracking_token'])->json('data.eta_at'))->not->toBeNull();

    // Rider: an active employee of this branch.
    [$emp, $other] = ($this->in)(function () {
        $owner = DB::connection('tenant')->table('users')->value('id');
        $make = function (string $code, string $branchId) use ($owner) {
            $eid = (string) Str::uuid7();
            DB::connection('tenant')->table('employees')->insert(['id' => $eid, 'business_id' => $this->main->business_id, 'employee_code' => $code,
                'first_name' => 'Ruwan', 'last_name' => 'Silva', 'employment_status' => 'active', 'created_by' => $owner, 'created_at' => now(), 'updated_at' => now()]);
            DB::connection('tenant')->table('employee_branches')->insert(['employee_id' => $eid, 'branch_id' => $branchId, 'business_id' => $this->main->business_id]);

            return $eid;
        };

        return [$make('R1', $this->main->id), $make('R2', $this->kandy->id)];
    });
    ($this->req)('cashier', 'PUT', "{$this->o}/orders/{$id}/rider", ['employee_id' => $other])->assertUnprocessable();
    ($this->req)('cashier', 'PUT', "{$this->o}/orders/{$id}/rider", ['employee_id' => $emp])->assertOk()
        ->assertJsonPath('data.rider.name', 'Ruwan Silva');

    $st('preparing')->assertOk();
    $st('ready')->assertOk()->assertJsonPath('data.next', ['out_for_delivery']);
    $st('completed')->assertStatus(409);
    $st('out_for_delivery')->assertOk();
    $d = $st('delivered')->assertOk()->assertJsonPath('data.online_status', 'delivered')->json('data');
    expect(array_column($d['events'], 'to'))->toBe(['pending', 'accepted', 'accepted', 'preparing', 'ready', 'out_for_delivery', 'delivered']);
    // Never marked paid by the online flow (decision 6).
    expect(($this->in)(fn () => DB::connection('tenant')->table('orders')->where('id', $d['order_id'])->value('status')))->toBe('open');

    // Append-only events.
    expect(fn () => ($this->in)(fn () => DB::connection('tenant')->table('online_order_events')->update(['reason' => 'x'])))->toThrow(Exception::class);
});

it('rejects with a reason and cancels the POS order', function () {
    ($this->setup)();
    ($this->place)()->assertCreated();
    $id = ($this->req)('cashier', 'GET', "{$this->o}/orders")->json('data.0.id');
    ($this->req)('cashier', 'POST', "{$this->o}/orders/{$id}/status", ['status' => 'rejected'])->assertUnprocessable();
    $r = ($this->req)('cashier', 'POST', "{$this->o}/orders/{$id}/status", ['status' => 'rejected', 'reason' => 'Out of stock'])->assertOk()
        ->assertJsonPath('data.reason', 'Out of stock')->assertJsonPath('data.order_status', 'cancelled')->json('data');
    expect(($this->req)('cashier', 'GET', "{$this->o}/orders")->json('data'))->toHaveCount(0);
    ($this->req)('cashier', 'GET', "{$this->o}/orders?status=rejected")->assertOk()->assertJsonPath('data.0.id', $r['id']);
});

it('throttles public order placement per IP', function () {
    ($this->setup)();
    foreach (range(1, 5) as $i) {
        ($this->place)([], '10.9.9.9')->assertCreated();
    }
    ($this->place)([], '10.9.9.9')->assertStatus(429)->assertJsonPath('error.code', 'rate_limited');
});

it('warns, never blocks, when seating at a table with a reservation soon (decision 9)', function () {
    $table = ($this->in)(fn () => DiningTable::query()->where('branch_id', $this->main->id)->whereNull('archived_at')->where('status', 'available')->orderBy('code')->first());
    $soon = CarbonImmutable::now('Asia/Colombo')->addMinutes(30)->toIso8601String();
    ($this->req)('cashier', 'POST', "{$this->b}/reservations", ['guest_name' => 'Sunil', 'party_size' => 2, 'starts_at' => $soon,
        'table_id' => $table->id, 'duration_minutes' => 15, 'status' => 'confirmed'])->assertCreated();

    $w = ($this->req)('cashier', 'POST', "{$this->b}/waitlist", ['guest_name' => 'Walk-in', 'party_size' => 2])->assertCreated()->json('data');
    $res = ($this->req)('cashier', 'POST', "{$this->b}/waitlist/{$w['id']}/status", ['status' => 'seated', 'table_id' => $table->id])->assertOk()
        ->assertJsonPath('data.status', 'seated')->assertJsonPath('meta.warnings.0.code', 'reservation_soon')->assertJsonPath('meta.warnings.0.guest_name', 'Sunil');
    expect(CarbonImmutable::parse($res->json('meta.warnings.0.starts_at'))->equalTo(CarbonImmutable::parse($soon)))->toBeTrue();

    // No warning when nothing is booked soon.
    $t2 = ($this->in)(fn () => DiningTable::query()->where('branch_id', $this->main->id)->whereNull('archived_at')->where('status', 'available')->orderBy('code')->first());
    $w2 = ($this->req)('cashier', 'POST', "{$this->b}/waitlist", ['guest_name' => 'Other', 'party_size' => 2])->json('data');
    ($this->req)('cashier', 'POST', "{$this->b}/waitlist/{$w2['id']}/status", ['status' => 'seated', 'table_id' => $t2->id])->assertOk()
        ->assertJsonPath('meta.warnings', []);
});
