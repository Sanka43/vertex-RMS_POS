<?php

use App\Modules\Pos\Shift;
use App\Modules\Users\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../M8/Setup.php';

/** M12 QA gaps (docs/m12-spec.md §b clock/rota, §c drawer expense). */
beforeEach(function () {
    m8Setup($this);
    $this->employee = fn () => ($this->req)('owner', 'POST', '/employees', ['employee_code' => 'Q'.random_int(100, 999999), 'first_name' => 'Nimal',
        'branch_ids' => [$this->main->id]])->assertCreated()->json('data');
});

it('unlocks PIN clock-in once the one-minute window passes', function () {
    config(['rms.staff.pin_max_attempts' => 2]);
    $e = ($this->employee)();
    ($this->req)('owner', 'PUT', "/employees/{$e['id']}/pin", ['pin' => '4321'])->assertOk();
    $clock = fn (string $pin) => ($this->req)('cashier', 'POST', "{$this->b}/attendance/clock", ['action' => 'in', 'employee_code' => $e['employee_code'], 'pin' => $pin]);
    $clock('0000')->assertUnprocessable();
    $clock('0000')->assertUnprocessable();
    $clock('4321')->assertStatus(429)->assertJsonPath('error.code', 'attendance_pin_locked');
    $this->travel(30)->seconds();
    $clock('4321')->assertStatus(429);
    $this->travel(31)->seconds();
    $clock('4321')->assertOk();
    expect(($this->in)(fn () => DB::connection('tenant')->table('attendance_records')->where('employee_id', $e['id'])->whereNull('clock_out_at')->count()))->toBe(1);
});

it('a correct PIN resets the wrong-PIN counter', function () {
    config(['rms.staff.pin_max_attempts' => 2]);
    $e = ($this->employee)();
    ($this->req)('owner', 'PUT', "/employees/{$e['id']}/pin", ['pin' => '4321'])->assertOk();
    $clock = fn (string $action, string $pin) => ($this->req)('cashier', 'POST', "{$this->b}/attendance/clock", ['action' => $action, 'employee_code' => $e['employee_code'], 'pin' => $pin]);
    $clock('in', '0000')->assertUnprocessable();
    $clock('in', '4321')->assertOk();
    $clock('out', '0000')->assertUnprocessable();
    $clock('out', '4321')->assertOk(); // would be 429 if the earlier miss still counted
});

it('links a drawer expense to its cash movement on the shift', function () {
    $cat = ($this->req)('manager', 'POST', '/finance/expense-categories', ['name' => 'Ice'])->assertCreated()->json('data.id');
    $shift = ($this->in)(fn () => Shift::query()->where('status', 'open')
        ->where('user_id', User::query()->where('email', "manager@{$this->tenant->slug}.test")->value('id'))->value('id'));
    $id = ($this->req)('manager', 'POST', "{$this->b}/expenses", ['category_id' => $cat, 'description' => 'Ice', 'amount' => '250',
        'payment_source' => 'drawer', 'shift_id' => $shift])->assertCreated()->json('data.id');
    $row = ($this->in)(fn () => DB::connection('tenant')->table('expenses')->where('id', $id)->first());
    expect($row->cash_movement_id)->not->toBeNull();
    $m = ($this->in)(fn () => DB::connection('tenant')->table('cash_movements')->where('id', $row->cash_movement_id)->first());
    expect($m->shift_id)->toBe($shift)->and($m->type)->toBe('out')->and($m->amount)->toBe('250.00');
});

it('lists rota shifts by branch-local dates, the way the week screen asks (from=Mon, to=Sun)', function () {
    $e = ($this->employee)();
    $tz = $this->main->timezone ?: 'Asia/Colombo';
    $mon = CarbonImmutable::now($tz)->addWeeks(2)->startOfWeek();
    $early = $mon->setTime(2, 0); // 02:00 local Monday = Sunday 20:30 UTC
    $sun = $mon->addDays(6)->setTime(10, 0);
    foreach ([$early, $sun] as $s) {
        ($this->req)('manager', 'POST', "{$this->b}/rota", ['employee_id' => $e['id'], 'starts_at' => $s->toIso8601String(),
            'ends_at' => $s->addHours(4)->toIso8601String()])->assertCreated();
    }
    $q = '?from='.$mon->toDateString().'&to='.$mon->addDays(6)->toDateString();
    expect(($this->req)('manager', 'GET', "{$this->b}/rota{$q}")->assertOk()->json('data'))->toHaveCount(2);
    ($this->req)('manager', 'POST', "{$this->b}/rota/publish", ['from' => $mon->toDateString(), 'to' => $mon->addDays(6)->toDateString()])->assertOk();
    expect(($this->in)(fn () => DB::connection('tenant')->table('rota_shifts')->where('employee_id', $e['id'])->where('published', true)->count()))->toBe(2);
});
