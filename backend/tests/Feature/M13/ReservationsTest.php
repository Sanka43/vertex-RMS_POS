<?php

use App\Modules\Tables\DiningTable;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../M8/Setup.php';

/** M13a reservations, waitlist and M12 carry-overs (docs/m13-spec.md §a, decisions 1–8). */
beforeEach(function () {
    m8Setup($this);
    $this->table = ($this->in)(fn () => DiningTable::query()->where('branch_id', $this->main->id)->whereNull('archived_at')->where('status', 'available')->orderBy('code')->first());
    $this->r = $this->b.'/reservations';
    $this->at = fn (string $rel) => CarbonImmutable::now('Asia/Colombo')->modify($rel)->toIso8601String();
    $this->book = fn (array $extra = [], string $who = 'cashier') => ($this->req)($who, 'POST', $this->r, $extra + [
        'guest_name' => 'Nimal', 'guest_phone' => '077 123 4567', 'party_size' => 2, 'starts_at' => ($this->at)('+3 hours')]);
    $this->status = fn (string $id, array $body, string $who = 'cashier') => ($this->req)($who, 'POST', "{$this->r}/{$id}/status", $body);
});

it('creates reservations with branch default duration and normalised phone, and lists by branch-local day', function () {
    ($this->req)('manager', 'PATCH', "/branches/{$this->main->id}", ['reservation_default_minutes' => 120])->assertOk();
    $r = ($this->book)()->assertCreated()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.duration_minutes', 120)
        ->assertJsonPath('data.guest_phone', '+94771234567')->assertJsonPath('data.source', 'phone')->json('data');
    ($this->book)(['party_size' => 101])->assertUnprocessable();
    ($this->book)(['special_requests' => str_repeat('x', 501)])->assertUnprocessable();

    // 23:30 Colombo tomorrow is 18:00 UTC: it belongs to tomorrow's local list, not the UTC date.
    $late = CarbonImmutable::now('Asia/Colombo')->addDay()->setTime(23, 30);
    ($this->book)(['starts_at' => $late->toIso8601String()])->assertCreated();
    $today = CarbonImmutable::now('Asia/Colombo')->toDateString();
    $list = ($this->req)('cashier', 'GET', "{$this->r}?date={$late->toDateString()}")->assertOk()->assertJsonPath('meta.branch_timezone', 'Asia/Colombo');
    expect($list->json('data'))->toHaveCount(1);
    expect(CarbonImmutable::parse($list->json('data.0.starts_at'))->equalTo($late))->toBeTrue();
    if ($r['starts_at'] && CarbonImmutable::parse($r['starts_at'])->setTimezone('Asia/Colombo')->toDateString() === $today) {
        ($this->req)('cashier', 'GET', "{$this->r}?date={$today}")->assertOk()->assertJsonPath('data.0.id', $r['id']);
    }
    ($this->req)('cashier', 'GET', "{$this->r}/{$r['id']}")->assertOk()->assertJsonPath('data.customer_notes', []);
    expect(($this->in)(fn () => DB::connection('tenant')->table('audit_logs')->where('entity_id', $r['id'])->count()))->toBeGreaterThan(0);
});

it('follows the status flow and refuses invalid transitions', function () {
    $r = ($this->book)()->json('data');
    ($this->status)($r['id'], ['status' => 'completed'])->assertStatus(409)->assertJsonPath('error.code', 'reservation_invalid_transition');
    ($this->status)($r['id'], ['status' => 'no_show'])->assertStatus(409)->assertJsonPath('error.code', 'reservation_invalid_transition'); // before starts_at
    ($this->status)($r['id'], ['status' => 'cancelled'])->assertUnprocessable(); // reason required
    ($this->status)($r['id'], ['status' => 'confirmed'])->assertOk()->assertJsonPath('data.status', 'confirmed');
    ($this->status)($r['id'], ['status' => 'seated'])->assertUnprocessable(); // no table
    ($this->status)($r['id'], ['status' => 'seated', 'table_id' => $this->table->id])->assertOk()->assertJsonPath('data.status', 'seated')
        ->assertJsonPath('data.table_id', $this->table->id);
    expect(($this->in)(fn () => DiningTable::query()->find($this->table->id)->status))->toBe('occupied');
    ($this->status)($r['id'], ['status' => 'cancelled', 'reason' => 'Changed mind'])->assertStatus(409);
    ($this->status)($r['id'], ['status' => 'completed'])->assertOk()->assertJsonPath('data.status', 'completed');
    expect(($this->in)(fn () => DiningTable::query()->find($this->table->id)->status))->toBe('available');
    ($this->req)('cashier', 'PATCH', "{$this->r}/{$r['id']}", ['party_size' => 3])->assertStatus(409)->assertJsonPath('error.code', 'reservation_not_editable');

    $c = ($this->book)()->json('data');
    ($this->status)($c['id'], ['status' => 'cancelled', 'reason' => 'Rain'])->assertOk()->assertJsonPath('data.cancel_reason', 'Rain');

    // No-show only after the time.
    $past = ($this->in)(fn () => DB::connection('tenant')->table('reservations')->where('id', $c['id'])->update(['status' => 'confirmed', 'starts_at' => now()->subMinutes(30)]));
    ($this->status)($c['id'], ['status' => 'no_show'])->assertOk()->assertJsonPath('data.status', 'no_show');
});

it('allocates tables without time overlap or over capacity, and can open a dine-in order on seating', function () {
    $t = $this->table;
    $a = ($this->book)(['table_id' => $t->id, 'starts_at' => ($this->at)('+3 hours'), 'duration_minutes' => 90])->assertCreated()->json('data');
    ($this->book)(['table_id' => $t->id, 'starts_at' => ($this->at)('+4 hours')])->assertStatus(409)->assertJsonPath('error.code', 'reservation_table_conflict');
    ($this->book)(['table_id' => $t->id, 'starts_at' => ($this->at)('+270 minutes')])->assertCreated(); // starts exactly when A ends
    ($this->book)(['table_id' => $t->id, 'party_size' => $t->seats + 1, 'starts_at' => ($this->at)('+10 hours')])->assertUnprocessable()->assertJsonPath('error.code', 'reservation_capacity');
    $kandyTable = ($this->in)(fn () => DiningTable::query()->where('branch_id', $this->kandy->id)->value('id'));
    if ($kandyTable) {
        ($this->book)(['table_id' => $kandyTable, 'starts_at' => ($this->at)('+20 hours')])->assertUnprocessable()->assertJsonValidationErrors('table_id', 'error.details');
    }
    // Cancelling frees the slot.
    ($this->status)($a['id'], ['status' => 'cancelled', 'reason' => 'Rain'])->assertOk();
    ($this->book)(['table_id' => $t->id, 'starts_at' => ($this->at)('+3 hours'), 'duration_minutes' => 60])->assertCreated();

    // Seat with open_order: dine-in order on the table, guest count = party.
    $s = ($this->book)(['starts_at' => ($this->at)('+30 hours'), 'status' => 'confirmed'])->json('data');
    $seated = ($this->status)($s['id'], ['status' => 'seated', 'table_id' => $t->id, 'open_order' => true])->assertOk()->json('data');
    expect($seated['order_id'])->not->toBeNull();
    ($this->req)('cashier', 'GET', "{$this->b}/orders/{$seated['order_id']}")->assertOk()->assertJsonPath('data.table.id', $t->id)->assertJsonPath('data.guest_count', 2);
});

it('runs the waitlist with positions and estimated waits', function () {
    $w = $this->b.'/waitlist';
    $a = ($this->req)('cashier', 'POST', $w, ['guest_name' => 'A', 'party_size' => 2, 'quoted_wait_minutes' => 15])->assertCreated()
        ->assertJsonPath('data.position', 1)->assertJsonPath('data.estimated_wait_minutes', 15)->json('data');
    $b = ($this->req)('cashier', 'POST', $w, ['guest_name' => 'B', 'party_size' => 4])->assertCreated()
        ->assertJsonPath('data.position', 2)->assertJsonPath('data.estimated_wait_minutes', null)->json('data');

    ($this->req)('cashier', 'POST', "{$w}/{$a['id']}/status", ['status' => 'notified'])->assertOk()->assertJsonPath('data.status', 'notified');
    ($this->in)(fn () => DB::connection('tenant')->table('waitlist_entries')->where('id', $a['id'])->update(['created_at' => now()->subMinutes(20)]));
    ($this->req)('cashier', 'POST', "{$w}/{$a['id']}/status", ['status' => 'seated', 'table_id' => $this->table->id])->assertOk()
        ->assertJsonPath('data.table_id', $this->table->id)->assertJsonPath('data.position', null);
    ($this->req)('cashier', 'POST', "{$w}/{$a['id']}/status", ['status' => 'left'])->assertStatus(409)->assertJsonPath('error.code', 'waitlist_invalid_transition');

    // B has no quote: the average of today's seated entries (20 min) is the estimate; B is now first.
    ($this->req)('cashier', 'GET', $w)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $b['id'])
        ->assertJsonPath('data.0.position', 1)->assertJsonPath('data.0.estimated_wait_minutes', 20)->assertJsonPath('meta.average_wait_minutes', 20);
    ($this->req)('cashier', 'GET', "{$w}?include_closed=1")->assertOk()->assertJsonCount(2, 'data');
    ($this->req)('cashier', 'POST', "{$w}/{$b['id']}/status", ['status' => 'left'])->assertOk()->assertJsonPath('data.status', 'left');
});

it('enforces branch scope, permissions and the module licence', function () {
    $r = ($this->book)()->json('data');
    ($this->req)('kandy.manager', 'GET', $this->r)->assertForbidden();
    ($this->req)('kandy.manager', 'GET', "/branches/{$this->kandy->id}/reservations/{$r['id']}")->assertNotFound();
    ($this->req)('kandy.manager', 'POST', "{$this->r}/{$r['id']}/status", ['status' => 'confirmed'])->assertForbidden();

    ($this->in)(fn () => DB::connection('tenant')->table('role_permissions')
        ->where('role_id', DB::connection('tenant')->table('roles')->where('name', 'Cashier')->value('id'))
        ->whereIn('permission_id', DB::connection('tenant')->table('permissions')->where('permission_code', 'reservations.manage')->pluck('id'))->delete());
    app('auth')->forgetGuards();
    ($this->book)()->assertForbidden();
    ($this->req)('cashier', 'GET', $this->r)->assertOk();

    $module = DB::connection('control')->table('platform_modules')->where('code', 'reservations')->value('id');
    DB::connection('control')->table('plan_modules')->where('module_id', $module)->delete();
    app('auth')->forgetGuards();
    ($this->req)('manager', 'GET', $this->r)->assertForbidden();
});

it('shows the next reservation on table tiles and reservations on the customer detail with notes', function () {
    $cust = ($this->req)('manager', 'POST', '/customers', ['first_name' => 'Sunil', 'phone' => '0711111111'])->assertCreated()->json('data');
    ($this->req)('manager', 'POST', "/customers/{$cust['id']}/notes", ['kind' => 'allergy', 'body' => 'Peanuts'])->assertCreated();
    $r = ($this->book)(['customer_id' => $cust['id'], 'guest_name' => null, 'guest_phone' => null, 'table_id' => $this->table->id, 'starts_at' => ($this->at)('+1 hour')])
        ->assertCreated()->assertJsonPath('data.guest_name', 'Sunil')->assertJsonPath('data.guest_phone', '+94711111111')->json('data');
    ($this->book)(['customer_id' => (string) Str::uuid()])->assertUnprocessable();

    ($this->req)('manager', 'GET', "{$this->r}/{$r['id']}")->assertOk()->assertJsonPath('data.customer_notes.0.body', 'Peanuts');
    $tile = collect(($this->req)('cashier', 'GET', "{$this->b}/tables")->assertOk()->json('data'))->firstWhere('id', $this->table->id);
    expect($tile['next_reservation'])->toMatchArray(['id' => $r['id'], 'guest_name' => 'Sunil']);
    $other = collect(($this->req)('cashier', 'GET', "{$this->b}/tables")->json('data'))->firstWhere('id', '!=', $this->table->id);
    expect($other['next_reservation'] ?? null)->toBeNull();

    ($this->req)('manager', 'GET', "/customers/{$cust['id']}")->assertOk()->assertJsonCount(1, 'data.recent_reservations')
        ->assertJsonPath('data.recent_reservations.0.id', $r['id'])->assertJsonPath('data.recent_reservations.0.party_size', 2);
});

it('limits PIN failures per device across employee codes', function () {
    config(['rms.staff.pin_device_max_attempts' => 3, 'rms.staff.pin_max_attempts' => 50]);
    $codes = [];
    foreach (range(1, 3) as $i) {
        $e = ($this->req)('owner', 'POST', '/employees', ['employee_code' => "D{$i}".random_int(100, 99999), 'first_name' => "E{$i}", 'branch_ids' => [$this->main->id]])->assertCreated()->json('data');
        ($this->req)('owner', 'PUT', "/employees/{$e['id']}/pin", ['pin' => '4321'])->assertOk();
        $codes[] = $e['employee_code'];
    }
    $clock = fn (string $code, string $pin) => ($this->req)('cashier', 'POST', "{$this->b}/attendance/clock", ['action' => 'in', 'employee_code' => $code, 'pin' => $pin]);
    foreach ($codes as $code) {
        $clock($code, '0000')->assertUnprocessable()->assertJsonPath('error.code', 'attendance_pin_invalid');
    }
    // Device is now locked, even for a different code with the right PIN.
    $clock($codes[0], '4321')->assertStatus(429)->assertJsonPath('error.code', 'attendance_pin_locked')->assertJsonPath('error.details.scope', 'device');
});

it('returns the branch timezone with the rota', function () {
    ($this->req)('manager', 'GET', "{$this->b}/rota?from=2026-01-01&to=2026-01-07")->assertOk()->assertJsonPath('meta.branch_timezone', 'Asia/Colombo');
});

it('counts device PIN attempts when they are made, so correct PINs do not use up the device limit (M13 review M1)', function () {
    config(['rms.staff.pin_device_max_attempts' => 2, 'rms.staff.pin_max_attempts' => 50]);
    $e = ($this->req)('owner', 'POST', '/employees', ['employee_code' => 'DV'.random_int(100, 99999), 'first_name' => 'Dev', 'branch_ids' => [$this->main->id]])->assertCreated()->json('data');
    ($this->req)('owner', 'PUT', "/employees/{$e['id']}/pin", ['pin' => '4321'])->assertOk();
    $clock = fn (string $action, string $pin) => ($this->req)('cashier', 'POST', "{$this->b}/attendance/clock", ['action' => $action, 'employee_code' => $e['employee_code'], 'pin' => $pin]);
    $clock('in', '4321')->assertOk();
    $clock('out', '4321')->assertOk();
    $clock('in', '4321')->assertOk(); // three correct PINs, limit 2: the reservations were given back
    $clock('out', '0000')->assertUnprocessable();
    $clock('out', '0000')->assertUnprocessable();
    $clock('out', '4321')->assertStatus(429)->assertJsonPath('error.details.scope', 'device');
});
