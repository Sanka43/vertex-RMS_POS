<?php

use App\Modules\Menu\MenuItem;
use App\Modules\Tables\DiningTable;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/../M8/Setup.php';

/** M13b QA edges (docs/m13-spec.md §b decisions 1–9, "### b. API"). */
beforeEach(function () {
    m8Setup($this);
    $this->o = $this->b.'/online';
    $this->origin = rtrim((string) config('app.url'), '/');
    ($this->in)(fn () => MenuItem::query()->whereIn('id', [$this->ids['kottuItem'], $this->ids['teaItem']])->get()
        ->each(fn ($i) => $i->forceFill(['channels' => ['pos', 'qr', 'online']])->save()));
    $this->setup = function (array $extra = [], ?string $branchUri = null, string $slug = 'main-cafe', string $who = 'manager') {
        $base = $branchUri ?? $this->o;
        ($this->req)($who, 'PUT', "{$base}/settings", $extra + ['public_slug' => $slug, 'enabled' => true, 'delivery_enabled' => true, 'minimum_order' => '0'])->assertOk();

        return ($this->req)($who, 'POST', "{$base}/zones", ['name' => 'Colombo 3', 'delivery_fee' => '250.00'])->assertCreated()->json('data');
    };
    $this->pub = function (string $method, string $uri, array $body = [], string $ip = '10.2.0.1'): TestResponse {
        app('auth')->forgetGuards();
        $h = ['X-Tenant' => $this->tenant->slug] + ($method === 'GET' ? [] : ['Origin' => $this->origin]);

        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->json($method, "/api/public/online{$uri}", $body, $h);
    };
    $this->line = fn (int $qty = 1) => ['menu_item_id' => $this->ids['teaItem'], 'variant_id' => $this->ids['tea'], 'qty' => $qty];
    $this->place = fn (array $extra = [], string $ip = '10.2.0.1', string $slug = 'main-cafe') => ($this->pub)('POST', "/{$slug}/orders", $extra + [
        'fulfilment' => 'pickup', 'name' => 'Kamal Perera', 'phone' => '077 123 4567', 'lines' => [($this->line)(1)],
        'idempotency_key' => Str::random(20)], $ip);
    $this->queueId = fn () => ($this->req)('cashier', 'GET', "{$this->o}/orders")->json('data.0.id');
    $this->st = fn (string $id, string $to, array $extra = []) => ($this->req)('cashier', 'POST', "{$this->o}/orders/{$id}/status", ['status' => $to] + $extra);
    $this->onlineCount = fn () => ($this->in)(fn () => DB::connection('tenant')->table('online_orders')->count());
});

it('refuses steps off the flow for pickup and after a terminal state', function () {
    ($this->setup)();
    ($this->place)()->assertCreated();
    $id = ($this->queueId)();
    foreach (['preparing', 'ready', 'completed', 'out_for_delivery', 'delivered', 'pending'] as $bad) {
        ($this->st)($id, $bad)->assertStatus(409)->assertJsonPath('error.code', 'online_invalid_transition')
            ->assertJsonPath('error.details.from', 'pending')->assertJsonPath('error.details.allowed', ['accepted', 'rejected', 'cancelled']);
    }
    ($this->st)($id, 'accepted')->assertOk();
    ($this->st)($id, 'preparing')->assertOk()->assertJsonPath('data.next', ['ready']);
    ($this->st)($id, 'cancelled', ['reason' => 'Too late'])->assertStatus(409); // only pending/accepted can cancel
    ($this->st)($id, 'ready')->assertOk()->assertJsonPath('data.next', ['completed']);
    ($this->st)($id, 'out_for_delivery')->assertStatus(409);
    ($this->st)($id, 'completed')->assertOk()->assertJsonPath('data.next', []);
    ($this->st)($id, 'rejected', ['reason' => 'Nope'])->assertStatus(409);
    // Pickup can never take a rider.
    ($this->req)('cashier', 'PUT', "{$this->o}/orders/{$id}/rider", ['employee_id' => null])->assertStatus(409)->assertJsonPath('error.code', 'online_rider_not_allowed');
});

it('needs a 3–255 character reason to cancel, and cancelling after accept also cancels the POS order and kitchen lines', function () {
    ($this->setup)();
    ($this->place)(['lines' => [['menu_item_id' => $this->ids['kottuItem'], 'variant_id' => $this->ids['kottu'], 'modifier_ids' => [$this->ids['mild']], 'qty' => 1]]])->assertCreated();
    $id = ($this->queueId)();
    ($this->st)($id, 'accepted')->assertOk();
    ($this->st)($id, 'cancelled')->assertUnprocessable();
    ($this->st)($id, 'cancelled', ['reason' => 'ab'])->assertUnprocessable();
    ($this->st)($id, 'cancelled', ['reason' => str_repeat('x', 256)])->assertUnprocessable();
    $d = ($this->st)($id, 'cancelled', ['reason' => 'Guest called'])->assertOk()->assertJsonPath('data.order_status', 'cancelled')->json('data');
    $order = ($this->in)(fn () => DB::connection('tenant')->table('orders')->where('id', $d['order_id'])->first());
    expect($order->cancel_reason)->toBe('Guest called');
    $live = ($this->in)(fn () => DB::connection('tenant')->table('kitchen_ticket_items')->whereIn('order_line_id',
        DB::connection('tenant')->table('order_lines')->where('order_id', $d['order_id'])->pluck('id'))->whereNotIn('status', ['cancelled', 'voided'])->count());
    expect($live)->toBe(0);
});

it('refuses to cancel an online order that has been paid at the POS', function () {
    ($this->setup)();
    ($this->place)()->assertCreated();
    $id = ($this->queueId)();
    ($this->st)($id, 'accepted')->assertOk();
    $orderId = ($this->req)('cashier', 'GET', "{$this->o}/orders/{$id}")->json('data.order_id');
    $version = ($this->in)(fn () => DB::connection('tenant')->table('orders')->where('id', $orderId)->value('version'));
    $bill = ($this->req)('cashier', 'POST', "{$this->b}/orders/{$orderId}/bill", ['version' => $version])->assertCreated()->json('data');
    ($this->pay)($orderId, $bill['id'], [['cash', $bill['grand_total']]]);
    ($this->st)($id, 'cancelled', ['reason' => 'Guest called'])->assertStatus(409)->assertJsonPath('error.code', 'order_not_cancellable');
});

it('compares the minimum with the subtotal before the fee, and a zone minimum overrides the branch minimum', function () {
    $zone = ($this->setup)();
    $sub = ($this->pub)('POST', '/main-cafe/quote', ['fulfilment' => 'pickup', 'lines' => [($this->line)(1)]])->assertOk()->json('data.totals.subtotal');
    // Branch minimum just above one tea; the fee (250) would push the total over it, but must not count.
    $min = bcadd($sub, '1.00', 2);
    ($this->req)('manager', 'PUT', "{$this->o}/settings", ['minimum_order' => $min])->assertOk();
    ($this->pub)('POST', '/main-cafe/quote', ['fulfilment' => 'delivery', 'zone_id' => $zone['id'], 'lines' => [($this->line)(1)]])
        ->assertUnprocessable()->assertJsonPath('error.code', 'online_below_minimum')->assertJsonPath('error.details.subtotal', $sub);
    // Lower zone minimum (0) overrides the higher branch one.
    ($this->req)('manager', 'PATCH', "{$this->o}/zones/{$zone['id']}", ['minimum_order' => '0'])->assertOk();
    ($this->pub)('POST', '/main-cafe/quote', ['fulfilment' => 'delivery', 'zone_id' => $zone['id'], 'lines' => [($this->line)(1)]])->assertOk();
    // Higher zone minimum overrides a lower branch one.
    ($this->req)('manager', 'PUT', "{$this->o}/settings", ['minimum_order' => '0'])->assertOk();
    ($this->req)('manager', 'PATCH', "{$this->o}/zones/{$zone['id']}", ['minimum_order' => '5000'])->assertOk();
    ($this->pub)('POST', '/main-cafe/quote', ['fulfilment' => 'delivery', 'zone_id' => $zone['id'], 'lines' => [($this->line)(1)]])
        ->assertJsonPath('error.code', 'online_below_minimum')->assertJsonPath('error.details.minimum', '5000.00');
    // Pickup still uses the branch minimum.
    ($this->pub)('POST', '/main-cafe/quote', ['fulfilment' => 'pickup', 'lines' => [($this->line)(1)]])->assertOk();
});

it('refuses an order over the LKR 100,000 cap and saves nothing', function () {
    ($this->setup)();
    ($this->in)(fn () => DB::connection('tenant')->table('item_variants')->where('id', $this->ids['tea'])->update(['base_price' => '2500.00']));
    $sub = ($this->pub)('POST', '/main-cafe/quote', ['fulfilment' => 'pickup', 'lines' => [($this->line)(1)]])->assertOk()->json('data.totals.grand_total');
    $qty = min(50, (int) ceil(100001 / max(1, (float) $sub)));
    $lines = array_fill(0, (int) ceil(100001 / max(1, (float) $sub) / $qty) + 1, ($this->line)($qty));
    ($this->place)(['lines' => $lines])->assertUnprocessable()->assertJsonPath('error.code', 'online_order_too_large');
    expect(($this->onlineCount)())->toBe(0);
});

it('scopes idempotency keys per branch, and a replay after the store closes still returns the first answer', function () {
    ($this->setup)();
    ($this->setup)([], "/branches/{$this->kandy->id}/online", 'kandy-cafe', 'owner');
    $key = Str::random(20);
    $a = ($this->place)(['idempotency_key' => $key])->assertCreated()->json('data');
    $b = ($this->place)(['idempotency_key' => $key], '10.2.0.2', 'kandy-cafe')->assertCreated()->json('data');
    expect($b['tracking_token'])->not->toBe($a['tracking_token']);
    expect(($this->onlineCount)())->toBe(2);
    ($this->req)('manager', 'PUT', "{$this->o}/settings", ['accepting_orders' => false])->assertOk();
    $again = ($this->place)(['idempotency_key' => $key])->json('data');
    expect($again['tracking_token'] ?? null)->toBe($a['tracking_token']);
});

it('the honeypot saves nothing; disabled or inactive stores are 404 on every public route', function () {
    ($this->setup)();
    ($this->place)(['website' => 'x'])->assertUnprocessable()->assertJsonPath('error.code', 'online_refused');
    expect(($this->onlineCount)())->toBe(0);
    ($this->req)('manager', 'PUT', "{$this->o}/settings", ['enabled' => false])->assertOk();
    ($this->pub)('POST', '/main-cafe/quote', ['fulfilment' => 'pickup', 'lines' => [($this->line)()]])->assertNotFound()->assertJsonPath('error.code', 'online_store_not_found');
    ($this->place)()->assertNotFound();
    ($this->req)('manager', 'PUT', "{$this->o}/settings", ['enabled' => true])->assertOk();
    ($this->in)(fn () => DB::connection('tenant')->table('branches')->where('id', $this->main->id)->update(['status' => 'inactive']));
    ($this->pub)('GET', '/main-cafe')->assertNotFound()->assertJsonPath('error.code', 'online_store_not_found');
});

it('refuses an inactive rider, and a rider once the delivery is closed; null clears', function () {
    $zone = ($this->setup)();
    ($this->place)(['fulfilment' => 'delivery', 'zone_id' => $zone['id'], 'address' => '1 Main St'])->assertCreated();
    $id = ($this->queueId)();
    [$active, $left] = ($this->in)(function () {
        $owner = DB::connection('tenant')->table('users')->value('id');
        $make = function (string $code, string $status) use ($owner) {
            $eid = (string) Str::uuid7();
            DB::connection('tenant')->table('employees')->insert(['id' => $eid, 'business_id' => $this->main->business_id, 'employee_code' => $code,
                'first_name' => 'Ruwan', 'employment_status' => $status, 'created_by' => $owner, 'created_at' => now(), 'updated_at' => now()]);
            DB::connection('tenant')->table('employee_branches')->insert(['employee_id' => $eid, 'branch_id' => $this->main->id, 'business_id' => $this->main->business_id]);

            return $eid;
        };

        return [$make('QA1', 'active'), $make('QA2', 'terminated')];
    });
    ($this->req)('cashier', 'PUT', "{$this->o}/orders/{$id}/rider", ['employee_id' => $left])->assertUnprocessable();
    ($this->req)('cashier', 'PUT', "{$this->o}/orders/{$id}/rider", ['employee_id' => (string) Str::uuid()])->assertUnprocessable();
    ($this->req)('cashier', 'PUT', "{$this->o}/orders/{$id}/rider", ['employee_id' => $active])->assertOk()->assertJsonPath('data.rider.employee_id', $active);
    ($this->req)('cashier', 'PUT', "{$this->o}/orders/{$id}/rider", ['employee_id' => null])->assertOk()->assertJsonPath('data.rider', null)->assertJsonPath('data.rider_assigned_at', null);
    ($this->st)($id, 'rejected', ['reason' => 'No rider'])->assertOk();
    ($this->req)('cashier', 'PUT', "{$this->o}/orders/{$id}/rider", ['employee_id' => $active])->assertStatus(409)->assertJsonPath('error.code', 'online_rider_not_allowed');
});

it('warns when seating a reservation with another booking soon, excluding itself and bookings past the window', function () {
    ($this->req)('manager', 'PATCH', "/branches/{$this->main->id}", ['reservation_default_minutes' => 60])->assertOk();
    $table = ($this->in)(fn () => DiningTable::query()->where('branch_id', $this->main->id)->whereNull('archived_at')->where('status', 'available')->orderBy('code')->first());
    $mk = fn (int $mins, string $name) => ($this->req)('cashier', 'POST', "{$this->b}/reservations", ['guest_name' => $name, 'party_size' => 2,
        'starts_at' => CarbonImmutable::now()->addMinutes($mins)->toIso8601String(), 'table_id' => $table->id, 'duration_minutes' => 15, 'status' => 'confirmed'])->assertCreated()->json('data');
    $now = $mk(1, 'Now');
    $soon = $mk(40, 'Soon');
    $mk(75, 'Later'); // past the 60-minute window
    ($this->req)('cashier', 'POST', "{$this->b}/reservations/{$now['id']}/status", ['status' => 'seated'])->assertOk()
        ->assertJsonCount(1, 'meta.warnings')->assertJsonPath('meta.warnings.0.reservation_id', $soon['id'])->assertJsonPath('meta.warnings.0.code', 'reservation_soon');
    // Non-seat changes still carry an empty list.
    ($this->req)('cashier', 'POST', "{$this->b}/reservations/{$soon['id']}/status", ['status' => 'cancelled', 'reason' => 'Rang'])->assertOk()->assertJsonPath('meta.warnings', []);
});

it('edits a reservation with PATCH (no status key in the body)', function () {
    $r = ($this->req)('cashier', 'POST', "{$this->b}/reservations", ['guest_name' => 'Ed', 'party_size' => 2,
        'starts_at' => CarbonImmutable::now()->addHours(3)->toIso8601String()])->assertCreated()->json('data');
    ($this->req)('cashier', 'PATCH', "{$this->b}/reservations/{$r['id']}", ['party_size' => 3])->assertOk()->assertJsonPath('data.party_size', 3);
});

it('throttles quotes per IP and repeated not-found answers, with Retry-After', function () {
    ($this->setup)();
    foreach (range(1, 30) as $i) {
        ($this->pub)('POST', '/main-cafe/quote', ['fulfilment' => 'pickup', 'lines' => [($this->line)()]], '10.3.0.1')->assertOk();
    }
    $r = ($this->pub)('POST', '/main-cafe/quote', ['fulfilment' => 'pickup', 'lines' => [($this->line)()]], '10.3.0.1')->assertStatus(429)->assertJsonPath('error.code', 'rate_limited');
    expect((int) $r->headers->get('Retry-After'))->toBeGreaterThan(0);
    ($this->pub)('POST', '/main-cafe/quote', ['fulfilment' => 'pickup', 'lines' => [($this->line)()]], '10.3.0.2')->assertOk(); // other IP unaffected

    foreach (range(1, 20) as $i) {
        ($this->pub)('GET', '/track/nope'.$i, [], '10.3.0.3')->assertNotFound();
    }
    ($this->pub)('GET', '/main-cafe', [], '10.3.0.3')->assertStatus(429); // a scanner is cut off from real stores too
});
