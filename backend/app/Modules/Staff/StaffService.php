<?php

namespace App\Modules\Staff;

use App\Core\Authorization\Access;
use App\Modules\Business\Branch;
use App\Modules\Users\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/** Scope and timesheet rules shared by the staff controllers (docs/m12-spec.md decisions 5–9). */
class StaffService
{
    public function __construct(private Access $access) {}

    /**
     * Employees the user may see for a permission: any employee of a business where the grant is business-wide,
     * otherwise employees assigned to a branch the grant covers.
     */
    public function visible(User $user, string $permission): Builder
    {
        $branches = $this->access->branchIds($user, $permission);
        $grants = $this->access->grants($user)->where('permission_code', $permission);
        $tenantWide = $grants->contains(fn ($g) => $g->business_id === null);
        $businesses = $grants->whereNull('branch_id')->pluck('business_id')->filter()->unique()->all();

        return Employee::query()->when(! $tenantWide, fn ($q) => $q->where(fn ($w) => $w->whereIn('business_id', $businesses)
            ->orWhereExists(fn ($e) => $e->from('employee_branches as eb')->whereColumn('eb.employee_id', 'employees.id')->whereIn('eb.branch_id', $branches))));
    }

    public function find(User $user, string $permission, string $id, bool $lock = false): Employee
    {
        $q = $this->visible($user, $permission);

        return ($lock ? $q->lockForUpdate() : $q)->findOrFail($id);
    }

    /** An employee assigned to the branch (else 404). */
    public function atBranch(Branch $branch, string $employeeId, bool $lock = false): Employee
    {
        $q = Employee::query()->where('business_id', $branch->business_id)
            ->whereExists(fn ($e) => $e->from('employee_branches as eb')->whereColumn('eb.employee_id', 'employees.id')->where('eb.branch_id', $branch->id));

        return ($lock ? $q->lockForUpdate() : $q)->find($employeeId) ?? throw (new ModelNotFoundException)->setModel(Employee::class, [$employeeId]);
    }

    public function canSeePay(User $user, Employee $e): bool
    {
        if ($this->access->allows($user, 'staff.pay.view', $e->business_id)) {
            return true;
        }

        return array_intersect($e->branchIds(), $this->access->branchIds($user, 'staff.pay.view')) !== [];
    }

    /**
     * Timesheet rows for a branch and period (decision 7): each attendance record matched to the employee's rota shift
     * at that branch that overlaps it most. Minutes: worked, scheduled, late, early_leave, overtime (worked past the
     * scheduled end or before its start beyond the scheduled length). Records with no rota shift count as regular time.
     *
     * @return list<array<string, mixed>>
     */
    public function timesheet(Branch $branch, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $grace = (int) config('rms.staff.late_grace_minutes');
        $records = AttendanceRecord::query()->where('branch_id', $branch->id)->where('clock_in_at', '>=', $from)->where('clock_in_at', '<', $to)
            ->orderBy('clock_in_at')->get();
        $employees = Employee::query()->whereIn('id', $records->pluck('employee_id')->unique())->get()->keyBy('id');
        $rota = RotaShift::query()->where('branch_id', $branch->id)->whereIn('employee_id', $records->pluck('employee_id')->unique())
            ->where('ends_at', '>', $from->subDay())->where('starts_at', '<', $to->addDay())->get()->groupBy('employee_id');
        $now = CarbonImmutable::now();

        return $records->map(function (AttendanceRecord $r) use ($rota, $employees, $grace, $now) {
            $in = CarbonImmutable::instance($r->clock_in_at);
            $out = $r->clock_out_at ? CarbonImmutable::instance($r->clock_out_at) : null;
            $worked = $out ? (int) $in->diffInMinutes($out) : null;
            $shift = null;
            $best = 0;
            foreach ($rota[$r->employee_id] ?? [] as $s) {
                $overlap = min(($out ?? $now)->getTimestamp(), $s->ends_at->getTimestamp()) - max($in->getTimestamp(), $s->starts_at->getTimestamp());
                if ($overlap > $best) {
                    [$best, $shift] = [$overlap, $s];
                }
            }
            $row = ['attendance_id' => $r->id, 'employee_id' => $r->employee_id, 'employee_name' => $employees[$r->employee_id]?->name(),
                'clock_in_at' => $in->toIso8601String(), 'clock_out_at' => $out?->toIso8601String(), 'source' => $r->source,
                'edited' => $r->edited_by !== null, 'stale_open' => $out === null && $in->diffInHours($now) >= AttendanceRecord::STALE_HOURS,
                'rota_shift_id' => $shift?->id, 'scheduled_start' => $shift?->starts_at->toIso8601String(), 'scheduled_end' => $shift?->ends_at->toIso8601String(),
                'worked_minutes' => $worked, 'scheduled_minutes' => $shift ? (int) $shift->starts_at->diffInMinutes($shift->ends_at) : null,
                'late_minutes' => 0, 'early_leave_minutes' => 0, 'overtime_minutes' => 0];
            if ($shift) {
                $late = (int) $shift->starts_at->diffInMinutes($in, false);
                $row['late_minutes'] = $late > $grace ? $late : 0;
                if ($out) {
                    $early = (int) $out->diffInMinutes($shift->ends_at, false);
                    $row['early_leave_minutes'] = max(0, $early);
                    $row['overtime_minutes'] = max(0, $worked - $row['scheduled_minutes']);
                }
            }

            return $row;
        })->values()->all();
    }
}
