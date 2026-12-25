<?php

use App\Modules\Kitchen\KitchenEvent;
use App\Modules\Menu\MenuItem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/../M8/Setup.php';

/** M13c self-service kiosk + carry-over (docs/m13-spec.md §c, decisions 1–6). */
beforeEach(function () {
    m8Setup($this);
    $this->origin = rtrim((string) config('app.url'), '/');
    // Kottu and tea are offered on the kiosk; everything else is not.
    ($this->in)(fn () => MenuItem::query()->whereIn('id', [$this->ids['kottuItem'], $this->ids['teaItem']])->get()
        ->each(fn ($i) => $i->forceFill(['channels' => ['pos', 'kiosk']])->save()));
    $this->kiosk = function (string $code = 'K1'): array {
        $k = ($this->req)('manager', 'POST', "{$this->b}/kiosks", ['kiosk_code' => $code, 'name' => "Front {$code}"])->assertCreated()->json('data');
        $p = ($this->req)('manager', 'POST', "{$this->b}/kiosks/{$k['id']}/pair")->assertOk()->json('data');

        return $k + ['token' => $p['device_token']];
    };
    $this->dev = function (?string $token, string $method, string $uri, array $body = [], string $ip = '10.3.0.1'): TestResponse {
        app('auth')->forgetGuards();
        $h = ['X-Tenant' => $this->tenant->slug] + ($token === null ? [] : ['X-Kiosk-Token' => $token]) + ($method === 'GET' ? [] : ['Origin' => $this->origin]);

        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->json($method, "/api/public/kiosk{$uri}", $body, $h);
    };
    $this->line = fn (int $qty = 1) => ['menu_item_id' => $this->ids['teaItem'], 'variant_id' => $this->ids['tea'], 'qty' => $qty];
    $this->place = fn (string $token, array $extra = []) => ($this->dev)($token, 'POST', '/orders', $extra + [
        'dining' => 'takeaway', 'lines' => [($this->line)(2)], 'idempotency_key' => Str::random(24)]);
    $this->kdsItems = fn (string $orderId) => ($this->in)(fn () => DB::connection('tenant')->table('kitchen_ticket_items')->whereIn('order_line_id',
        DB::connection('tenant')->table('order_lines')->where('order_id', $orderId)->pluck('id'))->count());
    $this->orderByNumber = fn (string $number) => ($this->in)(fn () => DB::connection('tenant')->table('orders')->where('order_number', $number)->first());
    $this->kottu = fn () => ['lines' => [['menu_item_id' => $this->ids['kottuItem'], 'variant_id' => $this->ids['kottu'], 'qty' => 1, 'modifier_ids' => [$this->ids['mild']]]]];
    $this->payAll = function (string $orderId) {
        $version = ($this->in)(fn () => DB::connection('tenant')->table('orders')->where('id', $orderId)->value('version'));
        $bill = ($this->req)('cashier', 'POST', "{$this->b}/orders/{$orderId}/bill", ['version' => $version])->assertCreated()->json('data');
        ($this->pay)($orderId, $bill['id'], [['cash', $bill['grand_total']]]);
    };
});

it('carry-over: refuses an online order idempotency key shorter than 16 characters', function () {
    ($this->req)('manager', 'PUT', "{$this->b}/online/settings", ['public_slug' => 'main-cafe', 'enabled' => true])->assertOk();
    ($this->in)(fn () => MenuItem::query()->whereKey($this->ids['teaItem'])->first()->forceFill(['channels' => ['pos', 'online']])->save());
    $body = ['fulfilment' => 'pickup', 'name' => 'Kamal', 'phone' => '0771234567', 'lines' => [($this->line)(1)]];
    $h = ['X-Tenant' => $this->tenant->slug, 'Origin' => $this->origin];
    $this->json('POST', '/api/public/online/main-cafe/orders', $body + ['idempotency_key' => str_repeat('a', 15)], $h)
        ->assertUnprocessable();
    app('auth')->forgetGuards();
    $this->json('POST', '/api/public/online/main-cafe/orders', $body + ['idempotency_key' => str_repeat('a', 16)], $h)->assertCreated();
});

it('manages kiosks with permission and branch scope; the token is shown once and stored hashed', function () {
    ($this->req)('cashier', 'GET', "{$this->b}/kiosks")->assertForbidden();
    ($this->req)('kandy.manager', 'POST', "{$this->b}/kiosks", ['kiosk_code' => 'K1', 'name' => 'Front'])->assertForbidden();
    ($this->req)('manager', 'POST', "{$this->b}/kiosks", ['kiosk_code' => 'bad code', 'name' => 'Front'])->assertUnprocessable();
    $k = ($this->kiosk)();
    ($this->req)('manager', 'POST', "{$this->b}/kiosks", ['kiosk_code' => 'k1', 'name' => 'Dup'])->assertUnprocessable();
    expect(strlen($k['token']))->toBe(48);
    $list = ($this->req)('manager', 'GET', "{$this->b}/kiosks")->assertOk()->json('data');
    expect($list)->toHaveCount(1)->and($list[0]['paired'])->toBeTrue()->and($list[0])->not->toHaveKey('device_token')->not->toHaveKey('token_hash');
    $row = ($this->in)(fn () => DB::connection('tenant')->table('kiosks')->find($k['id']));
    expect($row->token_hash)->not->toBe($k['token'])->not->toContain($k['token']);
    $audit = ($this->in)(fn () => DB::connection('tenant')->table('audit_logs')->where('entity_id', $k['id'])->pluck('new_values')->implode(' '));
    expect($audit)->not->toContain($row->token_hash);
    ($this->req)('manager', 'GET', "/branches/{$this->kandy->id}/kiosks")->assertForbidden();
});

it('authenticates the device by token: unknown, disabled and rotated tokens get 401 without detail', function () {
    $k = ($this->kiosk)();
    ($this->dev)($k['token'], 'GET', '/menu')->assertOk()->assertJsonPath('data.kiosk.kiosk_code', 'K1');
    ($this->dev)(null, 'GET', '/menu')->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    ($this->dev)('nope', 'GET', '/menu')->assertUnauthorized();
    // Re-pair rotates: the old token stops working.
    $new = ($this->req)('manager', 'POST', "{$this->b}/kiosks/{$k['id']}/pair")->assertOk()->json('data.device_token');
    ($this->dev)($k['token'], 'GET', '/menu')->assertUnauthorized();
    ($this->dev)($new, 'GET', '/menu')->assertOk();
    ($this->req)('manager', 'PATCH', "{$this->b}/kiosks/{$k['id']}", ['status' => 'disabled'])->assertOk();
    ($this->dev)($new, 'GET', '/menu')->assertUnauthorized()->assertJsonPath('message', 'This kiosk is not paired. Please ask staff.');
    ($this->req)('manager', 'POST', "{$this->b}/kiosks/{$k['id']}/pair")->assertStatus(409);
    expect(($this->in)(fn () => DB::connection('tenant')->table('kiosks')->find($k['id'])->last_seen_at))->not->toBeNull();
});

it('serves only kiosk-channel items and refuses others at order time, pricing on the server', function () {
    $k = ($this->kiosk)();
    $names = collect(($this->dev)($k['token'], 'GET', '/menu')->json('data.categories'))->flatMap(fn ($c) => collect($c['items'])->pluck('id'));
    expect($names->all())->toContain($this->ids['teaItem'])->toContain($this->ids['kottuItem']);
    ($this->in)(fn () => MenuItem::query()->whereKey($this->ids['kottuItem'])->first()->forceFill(['channels' => ['pos']])->save());
    ($this->place)($k['token'], ['lines' => [['menu_item_id' => $this->ids['kottuItem'], 'variant_id' => $this->ids['kottu'], 'qty' => 1, 'modifier_ids' => [$this->ids['mild']]]]])
        ->assertStatus(422);
    $q = ($this->dev)($k['token'], 'POST', '/quote', ['dining' => 'takeaway', 'lines' => [($this->line)(2) + ['price' => '1.00']]])->assertOk()->json('data');
    $d = ($this->place)($k['token'], ['lines' => [($this->line)(2) + ['price' => '1.00']], 'grand_total' => '1.00'])->assertCreated()->json('data');
    expect($d['totals']['grand_total'])->toBe($q['totals']['grand_total'])->not->toBe('1.00')
        ->and($d['status'])->toBe('awaiting_payment')->and($d['order_number'])->not->toBeEmpty();
    // Quote leaves nothing behind.
    expect(($this->in)(fn () => DB::connection('tenant')->table('kiosk_orders')->count()))->toBe(1);
});

it('places an unpaid takeaway or eat-in order with no table, idempotent per kiosk, and shows it as awaiting payment', function () {
    $k = ($this->kiosk)();
    $k2 = ($this->kiosk)('K2');
    $key = Str::random(20);
    $a = ($this->place)($k['token'], ['idempotency_key' => $key, 'dining' => 'eat_in', 'name' => 'Nimal Silva'])->assertCreated()->json('data');
    $again = ($this->place)($k['token'], ['idempotency_key' => $key, 'dining' => 'eat_in'])->assertCreated()->json('data');
    $other = ($this->place)($k2['token'], ['idempotency_key' => $key])->assertCreated()->json('data');
    expect($again['order_number'])->toBe($a['order_number'])->and($other['order_number'])->not->toBe($a['order_number']);
    ($this->place)($k['token'], ['idempotency_key' => str_repeat('b', 15)])->assertUnprocessable();

    $o = ($this->orderByNumber)($a['order_number']);
    expect($o->order_type)->toBe('dine_in')->and($o->table_id)->toBeNull()->and($o->opened_by)->toBeNull()
        ->and($o->kiosk_id)->toBe($k['id'])->and((string) $o->paid_total)->toBe('0.00');
    $ko = ($this->in)(fn () => DB::connection('tenant')->table('kiosk_orders')->where('order_id', $o->id)->first());
    expect($ko->customer_first_name)->toBe('Nimal');
    ($this->req)('cashier', 'GET', "{$this->b}/orders/{$o->id}")->assertOk()
        ->assertJsonPath('data.source', 'kiosk')->assertJsonPath('data.awaiting_payment', true);
});

it('refuses orders over LKR 100,000 and saves nothing', function () {
    $k = ($this->kiosk)();
    $kottu = ['menu_item_id' => $this->ids['kottuItem'], 'variant_id' => $this->ids['kottu'], 'qty' => 50, 'modifier_ids' => [$this->ids['mild']]];
    ($this->place)($k['token'], ['lines' => array_fill(0, 30, $kottu)])->assertUnprocessable()->assertJsonPath('error.code', 'kiosk_order_too_large');
    expect(($this->in)(fn () => DB::connection('tenant')->table('kiosk_orders')->count()))->toBe(0);
});

it('sends to the kitchen only when paid (on_payment), or at once (on_place)', function () {
    $k = ($this->kiosk)();
    ($this->req)('manager', 'GET', "{$this->b}/kiosk/settings")->assertOk()->assertJsonPath('data.send_to_kitchen', 'on_payment')
        ->assertJsonPath('data.unpaid_timeout_min', 30)->assertJsonPath('data.configured', false);
    $a = ($this->place)($k['token'], ($this->kottu)())->assertCreated()->json('data');
    $o = ($this->orderByNumber)($a['order_number']);
    expect(($this->kdsItems)($o->id))->toBe(0);
    // Billing at the counter does not send it yet (M5 D3 sends on bill for other orders).
    $version = ($this->in)(fn () => DB::connection('tenant')->table('orders')->where('id', $o->id)->value('version'));
    $bill = ($this->req)('cashier', 'POST', "{$this->b}/orders/{$o->id}/bill", ['version' => $version])->assertCreated()->json('data');
    expect(($this->kdsItems)($o->id))->toBe(0);
    ($this->pay)($o->id, $bill['id'], [['cash', $bill['grand_total']]]);
    expect(($this->kdsItems)($o->id))->toBeGreaterThan(0);
    expect(($this->in)(fn () => DB::connection('tenant')->table('kiosk_orders')->where('order_id', $o->id)->value('kitchen_sent_at')))->not->toBeNull();

    ($this->req)('cashier', 'PUT', "{$this->b}/kiosk/settings", ['send_to_kitchen' => 'on_place'])->assertForbidden();
    ($this->req)('manager', 'PUT', "{$this->b}/kiosk/settings", ['send_to_kitchen' => 'sometimes'])->assertUnprocessable();
    ($this->req)('manager', 'PUT', "{$this->b}/kiosk/settings", ['send_to_kitchen' => 'on_place', 'unpaid_timeout_min' => 10])->assertOk()
        ->assertJsonPath('data.configured', true)->assertJsonPath('data.unpaid_timeout_min', 10);
    $b = ($this->place)($k['token'], ($this->kottu)())->assertCreated()->json('data');
    expect(($this->kdsItems)(($this->orderByNumber)($b['order_number'])->id))->toBeGreaterThan(0);
});

it('auto-cancels unpaid kiosk orders after the timeout, never paid ones or ones in the kitchen', function () {
    $k = ($this->kiosk)();
    $unpaid = ($this->orderByNumber)(($this->place)($k['token'])->json('data.order_number'));
    $fresh = ($this->orderByNumber)(($this->place)($k['token'])->json('data.order_number'));
    $paid = ($this->orderByNumber)(($this->place)($k['token'])->json('data.order_number'));
    $billed = ($this->orderByNumber)(($this->place)($k['token'])->json('data.order_number'));
    ($this->payAll)($paid->id);
    $version = ($this->in)(fn () => DB::connection('tenant')->table('orders')->where('id', $billed->id)->value('version'));
    ($this->req)('cashier', 'POST', "{$this->b}/orders/{$billed->id}/bill", ['version' => $version])->assertCreated();
    ($this->in)(fn () => DB::connection('tenant')->table('orders')->whereIn('id', [$unpaid->id, $paid->id, $billed->id])
        ->update(['created_at' => now()->subMinutes(31)]));

    Artisan::call('rms:kiosk:expire');
    $status = fn ($o) => ($this->in)(fn () => DB::connection('tenant')->table('orders')->where('id', $o->id)->value('status'));
    expect($status($unpaid))->toBe('cancelled')->and($status($billed))->toBe('cancelled')
        ->and($status($fresh))->toBe('open')->and($status($paid))->toBe('paid');
    expect(($this->in)(fn () => DB::connection('tenant')->table('bills')->where('order_id', $billed->id)->value('status')))->toBe('void');
});

it('broadcasts kiosk.order.created on foh without customer details', function () {
    $k = ($this->kiosk)();
    Event::fake([KitchenEvent::class]);
    ($this->place)($k['token'], ['name' => 'Nimal Silva'])->assertCreated();
    $e = collect(Event::dispatched(KitchenEvent::class))->map(fn ($e) => $e[0])->filter(fn ($e) => $e->name === 'kiosk.order.created')->values();
    expect($e)->toHaveCount(1)->and($e[0]->channel)->toBe('foh')
        ->and(json_encode($e[0]->payload))->not->toContain('Nimal')->and($e[0]->payload)->toHaveKeys(['order_id', 'order_number', 'kiosk_id']);
});

it('throttles per kiosk: 10 orders a minute', function () {
    $k = ($this->kiosk)();
    for ($i = 0; $i < 10; $i++) {
        ($this->place)($k['token'])->assertCreated();
    }
    ($this->place)($k['token'])->assertStatus(429)->assertHeader('Retry-After');
    $k2 = ($this->kiosk)('K2');
    ($this->place)($k2['token'])->assertCreated();
});
