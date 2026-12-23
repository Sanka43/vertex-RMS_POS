<?php

use App\Modules\Menu\MenuScheduleService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../M10/QrSetup.php';

/**
 * M10c c7 (docs/m10c-spec.md §c7): scheduled menu items, enforced on POS, QR and offline sync.
 * "Now" is Friday 2026-12-25 15:00 Asia/Colombo (day_of_week 5).
 */
beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-25 15:00', 'Asia/Colombo'));
    qrSetup($this);
    Cache::flush();
    $this->o = "/branches/{$this->main->id}/orders";
    $this->put = fn (array $rows, string $who = 'owner', ?string $item = null) => ($this->req)($who, 'PUT', '/menu-items/'.($item ?? $this->ids['teaItem']).'/schedules', ['schedules' => $rows]);
    $this->row = fn (string $from, string $to, int $day = 5, ?string $branch = null) => ['branch_id' => $branch, 'day_of_week' => $day, 'start_time' => $from, 'end_time' => $to];
    $this->avail = fn (?string $branch = null) => ($this->in)(fn () => app(MenuScheduleService::class)->isAvailable($this->ids['teaItem'],
        $branch === 'kandy' ? $this->kandy : $this->main));
    $this->teaOrder = fn () => ($this->req)('cashier', 'POST', $this->o, ['order_type' => 'takeaway', 'lines' => [($this->teaLine)()]]);
});

afterEach(fn () => Carbon::setTestNow());

it('treats an item with no rows as always available and checks the window in Colombo time', function () {
    expect(($this->avail)())->toBeTrue();
    ($this->put)([($this->row)('14:00', '16:00')])->assertOk()->assertJsonPath('data.always_available', false);
    expect(($this->avail)())->toBeTrue();
    Carbon::setTestNow(Carbon::parse('2026-12-25 16:00', 'Asia/Colombo'));
    expect(($this->avail)())->toBeFalse(); // end is exclusive
    Carbon::setTestNow(Carbon::parse('2026-12-26 15:00', 'Asia/Colombo'));
    expect(($this->avail)())->toBeFalse(); // Saturday
    Carbon::setTestNow(Carbon::parse('2026-12-25 09:30', 'UTC')); // 15:00 Colombo
    expect(($this->avail)())->toBeTrue();
});

it('lets a branch row override the all-branch rows for that branch only', function () {
    ($this->put)([($this->row)('14:00', '16:00'), ($this->row)('08:00', '10:00', 5, $this->kandy->id)])->assertOk();
    expect(($this->avail)())->toBeTrue()->and(($this->avail)('kandy'))->toBeFalse();
});

it('refuses a POS add outside the window and flags available_now on the POS menu', function () {
    ($this->put)([($this->row)('07:00', '11:00')])->assertOk();
    ($this->teaOrder)()->assertStatus(422)->assertJsonPath('error.code', 'item_not_scheduled');
    $menu = ($this->req)('cashier', 'GET', "/branches/{$this->main->id}/menu")->assertOk()->json('data.categories');
    $items = collect($menu)->flatMap(fn ($c) => $c['items'])->keyBy('id');
    expect($items[$this->ids['teaItem']]['available_now'])->toBeFalse()->and($items[$this->ids['kottuItem']]['available_now'])->toBeTrue();

    ($this->put)([($this->row)('14:00', '16:00')])->assertOk();
    ($this->teaOrder)()->assertCreated();
});

it('hides an unscheduled item from the QR menu and refuses a QR order for it', function () {
    ($this->seat)('T1');
    ($this->put)([($this->row)('07:00', '11:00')])->assertOk();
    $tok = ($this->tokenFor)('T1')['token'];
    [$menu, $c] = ($this->scan)($tok);
    $menu->assertOk();
    $ids = collect($menu->json('data.categories'))->flatMap(fn ($cat) => array_column($cat['items'], 'id'));
    expect($ids)->not->toContain($this->ids['teaItem'])->and($ids)->toContain($this->ids['kottuItem']);
    ($this->submit)($tok, $c, [($this->qrLine)(1)])->assertStatus(422)->assertJsonPath('error.code', 'item_not_scheduled');
});

it('checks offline sync lines at occurred_at, not server now', function () {
    ($this->put)([($this->row)('14:00', '14:30')])->assertOk();
    $uid = ($this->in)(fn () => DB::connection('tenant')->table('users')->where('email', "cashier@{$this->tenant->slug}.test")->value('id'));
    // A fresh device per push: a second push from one device would sit before its last sync (backdating floor).
    $push = function (Carbon $at, ?string $device = null) use ($uid) {
        $device ??= ($this->req)('cashier', 'POST', '/sync/devices', ['branch_id' => $this->main->id, 'name' => 'Till '.Str::random(4)])->assertCreated()->json('data.device_id');
        $c = (string) Str::uuid();
        $ev = fn (string $type, array $p) => ['event_uuid' => (string) Str::uuid(), 'event_type' => $type, 'occurred_at' => $at->toIso8601String(), 'user_id' => $uid, 'payload' => $p];
        $r = ($this->req)('cashier', 'POST', '/sync/push', ['device_id' => $device, 'events' => [
            $ev('order.created', ['client_order_id' => $c, 'branch_id' => $this->main->id, 'order_type' => 'takeaway', 'tax_total' => '0.00', 'grand_total' => '0.00']),
            $ev('order.item_added', ['client_order_id' => $c, 'client_line_id' => (string) Str::uuid(), 'menu_item_id' => $this->ids['teaItem'],
                'variant_id' => $this->ids['tea'], 'quantity' => 1, 'unit_price' => '250.00']),
        ]])->assertOk();

        return [$c, $r->json('data'), $device];
    };
    $this->push = $push;
    $lines = fn (string $c) => ($this->in)(fn () => DB::connection('tenant')->table('order_lines')
        ->join('orders', 'orders.id', '=', 'order_lines.order_id')->where('orders.client_order_id', $c)->count());

    [$c1] = $push(Carbon::parse('2026-12-25 14:10', 'Asia/Colombo')); // server now 15:00 is outside, the sale was inside
    expect($lines($c1))->toBe(1);
    [$c2, $res] = $push(Carbon::parse('2026-12-25 14:45', 'Asia/Colombo'));
    expect($lines($c2))->toBe(0)->and(json_encode($res))->toContain('item_not_scheduled');
});

it('sends a line backdated before the device last sync or the shift start to the conflict queue', function () {
    ($this->put)([($this->row)('14:00', '14:30')])->assertOk();
    $uid = ($this->in)(fn () => DB::connection('tenant')->table('users')->where('email', "cashier@{$this->tenant->slug}.test")->value('id'));
    $device = ($this->req)('cashier', 'POST', '/sync/devices', ['branch_id' => $this->main->id, 'name' => 'Till 9'])->assertCreated()->json('data.device_id');
    $push = function (Carbon $at) use ($uid, &$device) {
        $c = (string) Str::uuid();
        $ev = fn (string $type, array $p) => ['event_uuid' => (string) Str::uuid(), 'event_type' => $type, 'occurred_at' => $at->toIso8601String(), 'user_id' => $uid, 'payload' => $p];
        $r = ($this->req)('cashier', 'POST', '/sync/push', ['device_id' => $device, 'events' => [
            $ev('order.created', ['client_order_id' => $c, 'branch_id' => $this->main->id, 'order_type' => 'takeaway', 'tax_total' => '0.00', 'grand_total' => '0.00']),
            $ev('order.item_added', ['client_order_id' => $c, 'client_line_id' => (string) Str::uuid(), 'menu_item_id' => $this->ids['teaItem'],
                'variant_id' => $this->ids['tea'], 'quantity' => 1, 'unit_price' => '250.00']),
        ]])->assertOk();
        app('auth')->forgetGuards();

        return [$c, $r->json('data.results.1')];
    };
    $lines = fn (string $c) => ($this->in)(fn () => DB::connection('tenant')->table('order_lines')
        ->join('orders', 'orders.id', '=', 'order_lines.order_id')->where('orders.client_order_id', $c)->count());

    // After the floor and inside the window: accepted (server now 15:00 is outside).
    [$c1, $r1] = $push(Carbon::parse('2026-12-25 14:10', 'Asia/Colombo'));
    expect($r1['status'])->toBe('accepted')->and($lines($c1))->toBe(1);

    // Before the device's last sync (15:00, set by the push above): conflict, line not added.
    [$c2, $r2] = $push(Carbon::parse('2026-12-25 14:20', 'Asia/Colombo'));
    expect($r2['status'])->toBe('conflict')->and($r2['conflict']['conflict_type'])->toBe('occurred_at_backdated')->and($lines($c2))->toBe(0);
    expect(($this->in)(fn () => DB::connection('tenant')->table('offline_sync_conflicts')->where('conflict_type', 'occurred_at_backdated')->where('resolution_status', 'open')->count()))->toBe(1);

    // Before the open shift start, on a device that never synced: conflict.
    ($this->in)(fn () => DB::connection('tenant')->table('shifts')->where('user_id', $uid)->where('status', 'open')
        ->update(['opened_at' => Carbon::parse('2026-12-25 14:05', 'Asia/Colombo')]));
    $fresh = ($this->req)('cashier', 'POST', '/sync/devices', ['branch_id' => $this->main->id, 'name' => 'Till 10'])->assertCreated()->json('data.device_id');
    app('auth')->forgetGuards();
    $device = $fresh; // the closure holds $device by reference
    [$c3, $r3] = $push(Carbon::parse('2026-12-25 14:00', 'Asia/Colombo'));
    expect($r3['status'])->toBe('conflict')->and($r3['conflict']['server_version']['shift_opened_at'])->not->toBeNull()->and($lines($c3))->toBe(0);
});

it('validates the schedule list, limits it to menu managers, and audits the change', function () {
    ($this->put)([($this->row)('10:00', '10:00')])->assertStatus(422)->assertJsonValidationErrors(['schedules.0.end_time'], 'error.details');
    ($this->put)([($this->row)('10:00', '12:00'), ($this->row)('11:00', '13:00')])->assertStatus(422)
        ->assertJsonValidationErrors(['schedules.1.start_time'], 'error.details');
    ($this->put)([($this->row)('10:00', '12:00', 5, (string) Str::uuid())])->assertStatus(422)
        ->assertJsonValidationErrors(['schedules.0.branch_id'], 'error.details');
    ($this->put)(array_map(fn ($i) => ($this->row)(sprintf('%02d:00', $i % 24), sprintf('%02d:30', $i % 24), intdiv($i, 24)), range(0, 50)))
        ->assertStatus(422)->assertJsonValidationErrors(['schedules'], 'error.details');
    ($this->put)([($this->row)('10:00', '12:00'), ($this->row)('12:00', '13:00'), ($this->row)('10:00', '12:00', 5, $this->kandy->id)])->assertOk();
    ($this->put)([($this->row)('10:00', '12:00')], 'cashier')->assertForbidden();

    $got = ($this->req)('cashier', 'GET', "/menu-items/{$this->ids['teaItem']}/schedules")->assertOk()->json('data');
    expect($got['schedules'])->toHaveCount(3)->and($got['schedules'][0])->toMatchArray(['branch_id' => null, 'day_of_week' => 5, 'start_time' => '10:00', 'end_time' => '12:00']);

    ($this->put)([])->assertOk()->assertJsonPath('data.always_available', true);
    $audits = ($this->in)(fn () => DB::connection('tenant')->table('audit_logs')->where('action', 'menu_schedule_updated')->orderBy('created_at')->get());
    expect($audits)->toHaveCount(2)
        ->and(json_decode($audits[1]->new_values, true))->toBe(['schedules' => []])
        ->and(json_decode($audits[1]->old_values, true)['schedules'])->toHaveCount(3);
});
