<?php

use App\Modules\Tables\DiningTable;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../M8/Setup.php';

/** M13a QA edges (docs/m13-spec.md §a decisions 2–4, 5, 7, 8). */
beforeEach(function () {
    m8Setup($this);
    $this->table = ($this->in)(fn () => DiningTable::query()->where('branch_id', $this->main->id)->whereNull('archived_at')->where('status', 'available')->orderBy('code')->first());
    $this->r = $this->b.'/reservations';
    $this->book = fn (array $extra = [], string $who = 'cashier') => ($this->req)($who, 'POST', $this->r, $extra + [
        'guest_name' => 'Nimal', 'party_size' => 2, 'starts_at' => CarbonImmutable::now()->addHours(3)->toIso8601String()]);
    $this->status = fn (string $id, array $body) => ($this->req)('cashier', 'POST', "{$this->r}/{$id}/status", $body);
    $this->setStart = fn (string $id, CarbonImmutable $t) => ($this->in)(fn () => DB::connection('tenant')->table('reservations')->where('id', $id)->update(['starts_at' => $t->utc()]));
});

it('allows back-to-back bookings on a table, refuses a one-minute overlap, and ignores cancelled ones', function () {
    $t0 = CarbonImmutable::now()->addDay()->startOfHour();
    $a = ($this->book)(['table_id' => $this->table->id, 'starts_at' => $t0->toIso8601String(), 'duration_minutes' => 60])->assertCreated()->json('data');
    ($this->book)(['table_id' => $this->table->id, 'starts_at' => $t0->addMinutes(60)->toIso8601String(), 'duration_minutes' => 60])->assertCreated();
    ($this->book)(['table_id' => $this->table->id, 'starts_at' => $t0->subMinutes(60)->toIso8601String(), 'duration_minutes' => 60])->assertCreated();
    ($this->book)(['table_id' => $this->table->id, 'starts_at' => $t0->addMinutes(59)->toIso8601String(), 'duration_minutes' => 15])
        ->assertStatus(409)->assertJsonPath('error.code', 'reservation_table_conflict');
    // PATCH re-checks the slot: stretching A into the next booking clashes.
    ($this->req)('cashier', 'PATCH', "{$this->r}/{$a['id']}", ['duration_minutes' => 61])->assertStatus(409)->assertJsonPath('error.code', 'reservation_table_conflict');
    ($this->status)($a['id'], ['status' => 'cancelled'])->assertUnprocessable(); // reason required
    ($this->status)($a['id'], ['status' => 'cancelled', 'reason' => 'ok'])->assertUnprocessable(); // min 3
    ($this->status)($a['id'], ['status' => 'cancelled', 'reason' => 'Guest rang'])->assertOk();
    ($this->book)(['table_id' => $this->table->id, 'starts_at' => $t0->addMinutes(10)->toIso8601String(), 'duration_minutes' => 30])->assertCreated();
});

it('refuses a party larger than the table on create, edit and waitlist seating', function () {
    $seats = $this->table->seats;
    ($this->book)(['table_id' => $this->table->id, 'party_size' => $seats + 1])->assertUnprocessable()
        ->assertJsonPath('error.code', 'reservation_capacity')->assertJsonPath('error.details.seats', $seats);
    $r = ($this->book)(['table_id' => $this->table->id, 'party_size' => $seats])->assertCreated()->json('data');
    ($this->req)('cashier', 'PATCH', "{$this->r}/{$r['id']}", ['party_size' => $seats + 1])->assertUnprocessable()->assertJsonPath('error.code', 'reservation_capacity');
    $w = ($this->req)('cashier', 'POST', "{$this->b}/waitlist", ['guest_name' => 'Big', 'party_size' => $seats + 1])->assertCreated()->json('data');
    ($this->req)('cashier', 'POST', "{$this->b}/waitlist/{$w['id']}/status", ['status' => 'seated', 'table_id' => $this->table->id])
        ->assertUnprocessable()->assertJsonPath('error.code', 'reservation_capacity');
    expect(($this->in)(fn () => DiningTable::query()->find($this->table->id)->status))->toBe('available'); // claim rolled back
});

it('refuses out-of-order transitions and closed-state edits; no-show only once the time has passed', function () {
    $r = ($this->book)()->json('data');
    ($this->status)($r['id'], ['status' => 'seated', 'table_id' => $this->table->id])->assertStatus(409)
        ->assertJsonPath('error.details.from', 'pending')->assertJsonPath('error.details.to', 'seated');
    ($this->status)($r['id'], ['status' => 'confirmed'])->assertOk();
    ($this->status)($r['id'], ['status' => 'completed'])->assertStatus(409)->assertJsonPath('error.code', 'reservation_invalid_transition');
    ($this->status)($r['id'], ['status' => 'no_show'])->assertStatus(409);
    ($this->setStart)($r['id'], CarbonImmutable::now()->subMinute());
    ($this->status)($r['id'], ['status' => 'no_show'])->assertOk()->assertJsonPath('data.status', 'no_show');
    ($this->status)($r['id'], ['status' => 'confirmed'])->assertStatus(409);
    ($this->req)('cashier', 'PATCH', "{$this->r}/{$r['id']}", ['party_size' => 3])->assertStatus(409)->assertJsonPath('error.code', 'reservation_not_editable');

    $c = ($this->book)()->json('data');
    ($this->status)($c['id'], ['status' => 'cancelled', 'reason' => 'Guest rang'])->assertOk();
    ($this->status)($c['id'], ['status' => 'seated', 'table_id' => $this->table->id])->assertStatus(409);
    expect(($this->in)(fn () => DB::connection('tenant')->table('audit_logs')->where('entity_id', $c['id'])->whereNotNull('user_id')->count()))->toBeGreaterThanOrEqual(2);
});

it('lists by branch-local day across the 00:00 and 05:30 Colombo boundaries', function () {
    $d = CarbonImmutable::now('Asia/Colombo')->addDays(3)->startOfDay();
    $ids = [];
    foreach (['before' => $d->subMinute(), 'midnight' => $d, 'utc_midnight' => $d->setTime(5, 29), 'after_utc' => $d->setTime(5, 30), 'last' => $d->setTime(23, 59)] as $k => $t) {
        $ids[$k] = ($this->book)(['starts_at' => $t->toIso8601String()])->assertCreated()->json('data.id');
    }
    $got = collect(($this->req)('cashier', 'GET', "{$this->r}?date={$d->toDateString()}")->assertOk()->assertJsonPath('meta.date', $d->toDateString())->json('data'))->pluck('id');
    expect($got->all())->toBe([$ids['midnight'], $ids['utc_midnight'], $ids['after_utc'], $ids['last']]);
    expect(collect(($this->req)('cashier', 'GET', "{$this->r}?date={$d->subDay()->toDateString()}")->json('data'))->pluck('id')->all())->toBe([$ids['before']]);
});

it('shows next_reservation from 30 minutes ago to 2 hours ahead, earliest first, pending/confirmed only', function () {
    $tile = fn () => collect(($this->req)('cashier', 'GET', "{$this->b}/tables")->assertOk()->json('data'))->firstWhere('id', $this->table->id)['next_reservation'];
    $mk = function (string $start, int $dur = 15) {
        $id = ($this->book)(['table_id' => $this->table->id, 'starts_at' => CarbonImmutable::now()->addDay()->addMinutes(random_int(0, 10000) * 20)->toIso8601String(), 'duration_minutes' => $dur])->assertCreated()->json('data.id');
        ($this->setStart)($id, CarbonImmutable::now()->modify($start));

        return $id;
    };
    $far = $mk('+2 hours +5 minutes');
    expect($tile())->toBeNull();
    $old = $mk('-35 minutes');
    expect($tile())->toBeNull();
    $later = $mk('+90 minutes');
    $soon = $mk('-25 minutes');
    expect($tile()['id'])->toBe($soon);
    ($this->status)($soon, ['status' => 'cancelled', 'reason' => 'Guest rang'])->assertOk();
    expect($tile()['id'])->toBe($later);
});

it('averages only today\'s seated waits at the branch and prefers the quote', function () {
    $w = $this->b.'/waitlist';
    $seat = function (int $minutes, string $when) use ($w) {
        $id = ($this->req)('cashier', 'POST', $w, ['guest_name' => 'G', 'party_size' => 2])->json('data.id');
        ($this->req)('cashier', 'POST', "{$w}/{$id}/status", ['status' => 'seated'])->assertOk();
        $seatedAt = CarbonImmutable::now()->modify($when);
        ($this->in)(fn () => DB::connection('tenant')->table('waitlist_entries')->where('id', $id)->update(['seated_at' => $seatedAt, 'created_at' => $seatedAt->subMinutes($minutes)]));
    };
    $seat(10, '-1 minute');
    $seat(30, '-2 minutes');
    $seat(200, '-2 days'); // yesterday-or-earlier: ignored
    ($this->req)('cashier', 'GET', $w)->assertOk()->assertJsonPath('meta.average_wait_minutes', 20);
    ($this->req)('cashier', 'POST', $w, ['guest_name' => 'Q', 'party_size' => 2, 'quoted_wait_minutes' => 0])->assertCreated()->assertJsonPath('data.estimated_wait_minutes', 0);
    ($this->req)('kandy.manager', 'GET', "/branches/{$this->kandy->id}/waitlist")->assertOk()->assertJsonPath('meta.average_wait_minutes', null);
});

it('device PIN lock stays on its branch and lifts after 10 minutes', function () {
    config(['rms.staff.pin_device_max_attempts' => 2, 'rms.staff.pin_max_attempts' => 50]);
    $e = ($this->req)('owner', 'POST', '/employees', ['employee_code' => 'V'.random_int(100, 99999), 'first_name' => 'V',
        'branch_ids' => [$this->main->id, $this->kandy->id]])->assertCreated()->json('data');
    ($this->req)('owner', 'PUT', "/employees/{$e['id']}/pin", ['pin' => '4321'])->assertOk();
    $main = fn (string $pin, string $action = 'in') => ($this->req)('cashier', 'POST', "{$this->b}/attendance/clock", ['action' => $action, 'employee_code' => $e['employee_code'], 'pin' => $pin]);
    $main('0000')->assertUnprocessable();
    $main('0000')->assertUnprocessable();
    $main('4321')->assertStatus(429)->assertJsonPath('error.details.scope', 'device');
    ($this->req)('kandy.manager', 'POST', "/branches/{$this->kandy->id}/attendance/clock", ['action' => 'in', 'employee_code' => $e['employee_code'], 'pin' => '4321'])->assertOk();
    ($this->req)('kandy.manager', 'POST', "/branches/{$this->kandy->id}/attendance/clock", ['action' => 'out', 'employee_code' => $e['employee_code'], 'pin' => '4321'])->assertOk();
    $this->travel(9)->minutes();
    $main('4321')->assertStatus(429);
    $this->travel(61)->seconds();
    $main('4321')->assertOk();
});

it('lists a Sunday rota shift for a Mon–Sun week in branch time (M12 QA carry-over)', function () {
    $e = ($this->req)('owner', 'POST', '/employees', ['employee_code' => 'R'.random_int(100, 99999), 'first_name' => 'R', 'branch_ids' => [$this->main->id]])->json('data');
    $mon = CarbonImmutable::now('Asia/Colombo')->addWeeks(2)->startOfWeek();
    foreach ([$mon->setTime(2, 0), $mon->addDays(6)->setTime(20, 0)] as $s) {
        ($this->req)('manager', 'POST', "{$this->b}/rota", ['employee_id' => $e['id'], 'starts_at' => $s->toIso8601String(), 'ends_at' => $s->addHours(3)->toIso8601String()])->assertCreated();
    }
    expect(($this->req)('manager', 'GET', "{$this->b}/rota?from={$mon->toDateString()}&to={$mon->addDays(6)->toDateString()}")->assertOk()->json('data'))->toHaveCount(2);
});
