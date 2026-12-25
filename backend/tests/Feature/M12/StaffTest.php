<?php

use App\Modules\Pos\CashDrawer;
use App\Modules\Pos\Shift;
use App\Modules\Users\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../M8/Setup.php';

/** M12b staff (docs/m12-spec.md decisions 5–9, §b). */
beforeEach(function () {
    m8Setup($this);
    $this->userId = fn (string $who) => ($this->in)(fn () => User::query()->where('email', "{$who}@{$this->tenant->slug}.test")->value('id'));
    $this->employee = fn (array $extra = [], string $who = 'owner') => ($this->req)($who, 'POST', '/employees', $extra + [
        'employee_code' => 'E'.random_int(100, 999999), 'first_name' => 'Kamal', 'last_name' => 'Perera', 'nic' => '199012345678',
        'hourly_rate' => '400.00', 'branch_ids' => [$this->main->id]]);
    $this->at = fn (string $rel) => CarbonImmutable::now()->startOfDay()->modify($rel)->toIso8601String();
});

it('creates employees with masked NIC, hides pay without staff.pay.view, and scopes writes to branches', function () {
    $e = ($this->employee)()->assertCreated()->assertJsonPath('data.nic_masked', '********5678')->assertJsonPath('data.hourly_rate', '400.00')
        ->assertJsonMissingPath('data.nic_encrypted')->json('data');
    expect(json_encode(($this->in)(fn () => DB::connection('tenant')->table('audit_logs')->where('entity_id', $e['id'])->get())))->not->toContain('199012345678');
    expect(($this->in)(fn () => DB::connection('tenant')->table('employees')->where('id', $e['id'])->value('nic_encrypted')))->not->toContain('1990123');

    // Manager: no pay visibility, cannot set a rate, cannot write a Kandy employee.
    ($this->req)('manager', 'GET', "/employees/{$e['id']}")->assertOk()->assertJsonPath('data.hourly_rate', null)->assertJsonPath('data.pay_visible', false);
    ($this->req)('manager', 'POST', '/employees', ['employee_code' => 'M1', 'first_name' => 'A', 'hourly_rate' => '1', 'branch_ids' => [$this->main->id]])->assertForbidden();
    ($this->req)('manager', 'POST', '/employees', ['employee_code' => 'M1', 'first_name' => 'A', 'branch_ids' => [$this->kandy->id]])->assertForbidden();
    ($this->req)('manager', 'POST', '/employees', ['employee_code' => 'M1', 'first_name' => 'A', 'branch_ids' => [$this->main->id]])->assertCreated();
    ($this->req)('owner', 'POST', '/employees', ['employee_code' => 'M1', 'first_name' => 'B', 'branch_ids' => [$this->main->id]])->assertStatus(409)->assertJsonPath('error.code', 'employee_code_taken');
    ($this->req)('kandy.manager', 'GET', "/employees/{$e['id']}")->assertNotFound();
    ($this->req)('cashier', 'GET', '/employees')->assertForbidden();

    // Linking a login is 1:1.
    $uid = ($this->userId)('cashier');
    ($this->req)('owner', 'PATCH', "/employees/{$e['id']}", ['user_id' => $uid])->assertOk()->assertJsonPath('data.user_id', $uid);
    ($this->req)('owner', 'POST', '/employees', ['employee_code' => 'X2', 'first_name' => 'C', 'user_id' => $uid, 'branch_ids' => [$this->main->id]])
        ->assertStatus(409)->assertJsonPath('error.code', 'user_already_linked');
});

it('refuses overlapping rota shifts and publishes a range', function () {
    $e = ($this->employee)()->json('data');
    $s = ($this->req)('manager', 'POST', "{$this->b}/rota", ['employee_id' => $e['id'], 'starts_at' => ($this->at)('+1 day 09:00'), 'ends_at' => ($this->at)('+1 day 17:00')])
        ->assertCreated()->assertJsonPath('data.published', false)->json('data');
    ($this->req)('manager', 'POST', "{$this->b}/rota", ['employee_id' => $e['id'], 'starts_at' => ($this->at)('+1 day 16:00'), 'ends_at' => ($this->at)('+1 day 20:00')])
        ->assertStatus(409)->assertJsonPath('error.code', 'rota_overlap');
    ($this->req)('manager', 'POST', "{$this->b}/rota", ['employee_id' => $e['id'], 'starts_at' => ($this->at)('+1 day 17:00'), 'ends_at' => ($this->at)('+1 day 20:00')])->assertCreated();
    ($this->req)('manager', 'PUT', "{$this->b}/rota/{$s['id']}", ['ends_at' => ($this->at)('+1 day 18:00')])->assertStatus(409)->assertJsonPath('error.code', 'rota_overlap');
    ($this->req)('manager', 'POST', "{$this->b}/rota/publish", ['from' => ($this->at)('+1 day'), 'to' => ($this->at)('+2 days')])->assertOk()->assertJsonPath('data.updated', 2);
    ($this->req)('manager', 'GET', "{$this->b}/rota?from=".urlencode(($this->at)('+0 day')).'&to='.urlencode(($this->at)('+3 days')))->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.published', true);
    ($this->req)('kandy.manager', 'GET', "{$this->b}/rota?from=2026-01-01&to=2026-01-02")->assertForbidden();
    ($this->req)('manager', 'DELETE', "{$this->b}/rota/{$s['id']}")->assertOk();
});

it('clocks in and out by PIN or self, refusing bad PINs, double clock-ins and unassigned branches', function () {
    $e = ($this->employee)()->json('data');
    ($this->req)('owner', 'PUT', "/employees/{$e['id']}/pin", ['pin' => '12a'])->assertUnprocessable();
    ($this->req)('owner', 'PUT', "/employees/{$e['id']}/pin", ['pin' => '4321'])->assertOk()->assertJsonPath('data.has_pin', true);
    $clock = fn (array $b, string $who = 'cashier', ?string $branch = null) => ($this->req)($who, 'POST', ($branch ?? $this->b).'/attendance/clock', $b);

    $clock(['action' => 'in', 'employee_code' => $e['employee_code'], 'pin' => '0000'])->assertUnprocessable()->assertJsonPath('error.code', 'attendance_pin_invalid');
    $clock(['action' => 'out', 'employee_code' => $e['employee_code'], 'pin' => '4321'])->assertStatus(409)->assertJsonPath('error.code', 'attendance_not_open');
    $clock(['action' => 'in', 'employee_code' => $e['employee_code'], 'pin' => '4321'])->assertOk()->assertJsonPath('data.source', 'pin');
    $clock(['action' => 'in', 'employee_code' => $e['employee_code'], 'pin' => '4321'])->assertStatus(409)->assertJsonPath('error.code', 'attendance_open');
    $clock(['action' => 'in', 'employee_code' => $e['employee_code'], 'pin' => '4321'], 'kandy.manager', "/branches/{$this->kandy->id}")
        ->assertUnprocessable()->assertJsonPath('error.code', 'employee_not_at_branch');
    $clock(['action' => 'out', 'employee_code' => $e['employee_code'], 'pin' => '4321'])->assertOk()->assertJsonPath('data.clock_out_at', fn ($v) => $v !== null);

    // Self clock needs a linked login.
    $clock(['action' => 'in'])->assertUnprocessable()->assertJsonPath('error.code', 'employee_not_linked');
    ($this->req)('owner', 'PATCH', "/employees/{$e['id']}", ['user_id' => ($this->userId)('cashier')])->assertOk();
    $clock(['action' => 'in'])->assertOk()->assertJsonPath('data.source', 'self');

    ($this->req)('owner', 'PATCH', "/employees/{$e['id']}", ['employment_status' => 'terminated'])->assertOk();
    $clock(['action' => 'out'])->assertUnprocessable()->assertJsonPath('error.code', 'employee_not_active');
});

it('flags stale open clock-ins, and audits manager edits with a reason', function () {
    $e = ($this->employee)()->json('data');
    $r = ($this->req)('manager', 'POST', "{$this->b}/attendance", ['employee_id' => $e['id'], 'clock_in_at' => now()->subHours(20)->toIso8601String(), 'reason' => 'forgot'])
        ->assertCreated()->assertJsonPath('data.source', 'manager')->assertJsonPath('data.stale_open', true)->json('data');
    ($this->req)('manager', 'POST', "{$this->b}/attendance", ['employee_id' => $e['id'], 'clock_in_at' => now()->subHours(2)->toIso8601String(), 'reason' => 'dup'])
        ->assertStatus(409);
    ($this->req)('manager', 'GET', "{$this->b}/attendance?open=1")->assertOk()->assertJsonPath('data.0.stale_open', true);
    ($this->req)('manager', 'PATCH', "{$this->b}/attendance/{$r['id']}", ['clock_out_at' => now()->subHours(12)->toIso8601String()])->assertUnprocessable();
    ($this->req)('manager', 'PATCH', "{$this->b}/attendance/{$r['id']}", ['clock_out_at' => now()->subHours(12)->toIso8601String(), 'reason' => 'left at 8'])
        ->assertOk()->assertJsonPath('data.worked_minutes', 480)->assertJsonPath('data.stale_open', false)->assertJsonPath('data.edit_reason', 'left at 8');
    $log = ($this->in)(fn () => DB::connection('tenant')->table('audit_logs')->where('entity_id', $r['id'])->where('action', 'attendance.edited')->first());
    expect($log)->not->toBeNull()->and($log->new_values)->toContain('left at 8');
    ($this->req)('cashier', 'GET', "{$this->b}/attendance")->assertForbidden();
});

it('builds a timesheet against the rota and a payroll CSV with overtime', function () {
    $e = ($this->employee)()->json('data');
    $tz = 'Asia/Colombo';
    $day = CarbonImmutable::now($tz)->subDays(2)->startOfDay();
    ($this->req)('manager', 'POST', "{$this->b}/rota", ['employee_id' => $e['id'], 'starts_at' => $day->setTime(9, 0)->toIso8601String(), 'ends_at' => $day->setTime(17, 0)->toIso8601String()])->assertCreated();
    ($this->req)('manager', 'POST', "{$this->b}/attendance", ['employee_id' => $e['id'], 'clock_in_at' => $day->setTime(9, 20)->toIso8601String(),
        'clock_out_at' => $day->setTime(19, 20)->toIso8601String(), 'reason' => 'paper sheet'])->assertCreated();
    $q = '?from='.$day->toDateString().'&to='.$day->toDateString();
    $row = ($this->req)('manager', 'GET', "{$this->b}/timesheet{$q}")->assertOk()->json('data.rows.0');
    expect($row)->toMatchArray(['worked_minutes' => 600, 'scheduled_minutes' => 480, 'late_minutes' => 20, 'early_leave_minutes' => 0, 'overtime_minutes' => 120]);

    ($this->req)('manager', 'GET', "{$this->b}/payroll-export{$q}")->assertForbidden(); // no staff.pay.view
    $csv = ($this->req)('owner', 'GET', "{$this->b}/payroll-export{$q}")->assertOk()->getContent();
    // regular 8h × 400 = 3200 + overtime 2h × 400 × 1.5 = 1200 → 4400.00
    expect($csv)->toContain('"regular_hours","overtime_hours","hourly_rate","gross_estimate"')->toContain('"8.00","2.00","400.00","4400.00"');
});

it('reports staff performance and links shifts to the employee', function () {
    $e = ($this->employee)(['user_id' => ($this->userId)('cashier')])->json('data');
    $linked = ($this->in)(fn () => DB::connection('tenant')->table('shifts')->where('user_id', ($this->userId)('cashier'))->value('employee_id'));
    expect($linked)->toBeNull(); // the m3 shift was opened before the employee existed
    [$o, $bill] = ($this->billed)(['order_type' => 'takeaway', 'lines' => [($this->kottuLine)(2)]]);
    ($this->pay)($o['id'], $bill['id'], [['cash', $bill['grand_total']]]);
    $rows = ($this->req)('owner', 'GET', '/reports/staff-performance?branch_ids[]='.$this->main->id)->assertOk()->json('data.rows');
    $mine = collect($rows)->firstWhere('employee_id', $e['id']);
    expect($mine)->not->toBeNull()->and($mine['orders'])->toBeGreaterThanOrEqual(1)->and($mine['avg_bill'])->not->toBe('0.00');
    ($this->req)('kandy.manager', 'GET', '/reports/staff-performance?branch_ids[]='.$this->main->id)->assertForbidden();
});

it('locks PIN clock-in after the configured number of wrong PINs', function () {
    config(['rms.staff.pin_max_attempts' => 3]);
    $e = ($this->employee)()->json('data');
    ($this->req)('owner', 'PUT', "/employees/{$e['id']}/pin", ['pin' => '4321'])->assertOk();
    $clock = fn (string $pin) => ($this->req)('cashier', 'POST', "{$this->b}/attendance/clock", ['action' => 'in', 'employee_code' => $e['employee_code'], 'pin' => $pin]);
    foreach (range(1, 3) as $i) {
        $clock('0000')->assertUnprocessable()->assertJsonPath('error.code', 'attendance_pin_invalid');
    }
    $clock('4321')->assertStatus(429)->assertJsonPath('error.code', 'attendance_pin_locked'); // even the right PIN, until the minute passes
    expect(($this->in)(fn () => DB::connection('tenant')->table('attendance_records')->where('employee_id', $e['id'])->count()))->toBe(0);
});

it('sets shifts.employee_id when a linked user opens a cashier shift', function () {
    $uid = ($this->userId)('cashier');
    $e = ($this->employee)(['user_id' => $uid])->json('data');
    $open = ($this->in)(fn () => Shift::query()->where('user_id', $uid)->where('status', Shift::OPEN)->value('id')); // the m3 setup shift
    ($this->req)('cashier', 'POST', "{$this->b}/shifts/{$open}/close", ['counted_cash' => '0.00'])->assertOk();
    $drawer = ($this->in)(fn () => CashDrawer::create(['branch_id' => $this->main->id, 'name' => 'Till linked'])->id);
    $shift = ($this->req)('cashier', 'POST', "{$this->b}/shifts", ['cash_drawer_id' => $drawer, 'opening_float' => '1000.00'])->assertCreated()->json('data');
    expect(($this->in)(fn () => DB::connection('tenant')->table('shifts')->where('id', $shift['id'])->value('employee_id')))->toBe($e['id']);
});

it('keeps the PIN lockout when the employee code case changes (M12 review M1)', function () {
    config(['rms.staff.pin_max_attempts' => 2]);
    $e = ($this->employee)()->json('data');
    ($this->req)('owner', 'PUT', "/employees/{$e['id']}/pin", ['pin' => '4321'])->assertOk();
    $clock = fn (string $code, string $pin) => ($this->req)('cashier', 'POST', "{$this->b}/attendance/clock", ['action' => 'in', 'employee_code' => $code, 'pin' => $pin]);
    $clock($e['employee_code'], '0000')->assertUnprocessable();
    $clock(strtolower($e['employee_code']), '0000')->assertUnprocessable();
    $clock($e['employee_code'], '4321')->assertStatus(429)->assertJsonPath('error.code', 'attendance_pin_locked');
});
