<?php

namespace App\Modules\Staff;

use App\Core\Audit\Audit;
use App\Core\Authorization\Access;
use App\Core\Http\ApiResponse;
use App\Core\Http\RuleViolation;
use App\Core\Tenant\TenantManager;
use App\Modules\Business\Branch;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Attendance (docs/m12-spec.md §b, decision 7). Clock in/out by employee code + PIN (shared device) or as the signed-in
 * user's own linked employee. Manager create/edit needs a reason and is audited. Open clock-ins older than 16h are
 * flagged stale_open, never auto-closed.
 */
class AttendanceController
{
    public function __construct(private Access $access, private StaffService $staff, private TenantManager $tenants) {}

    public function clock(Request $request, Branch $branch): JsonResponse
    {
        $user = $request->user();
        $this->access->authorizeBranch($user, 'attendance.clock', $branch);
        $data = $request->validate(['action' => ['required', 'in:in,out'], 'employee_code' => ['required_with:pin', 'nullable', 'string', 'max:20'],
            'pin' => ['required_with:employee_code', 'nullable', 'string', 'max:6']]);

        $byPin = isset($data['employee_code']);
        $ip = (string) $request->ip();
        $out = DB::connection('tenant')->transaction(function () use ($data, $branch, $user, $byPin, $ip) {
            if ($byPin) {
                // M13a decision 7: also limit per device (tenant + branch + IP) so one terminal cannot spray PINs across employee codes.
                // A correct PIN does not reset this counter, so a known PIN cannot be used to keep guessing others.
                $device = 'attendance-pin-device:'.$this->tenants->current()?->id.':'.$branch->id.':'.$ip;
                // Reserve the attempt atomically before checking (M13 review M1): a check-then-hit let a parallel burst across
                // employee codes pass the device limit, since the employee row lock only serialises one code. Given back on success.
                if (RateLimiter::increment($device, 600) > (int) config('rms.staff.pin_device_max_attempts')) {
                    throw new RuleViolation('attendance_pin_locked', 'Too many wrong PINs on this device. Try again in 10 minutes.', 429, ['scope' => 'device']);
                }
                $key = 'attendance-pin:'.$this->tenants->current()?->id.':'.$branch->id.':'.mb_strtolower($data['employee_code']);
                // Lock the employee row first so concurrent guesses for one code are serialised behind the attempt check
                // (the limiter lives in the control-DB cache and commits at once). M12 review M1.
                $e = Employee::query()->where('business_id', $branch->business_id)->where('employee_code', $data['employee_code'])->lockForUpdate()->first();
                if (RateLimiter::tooManyAttempts($key, (int) config('rms.staff.pin_max_attempts'))) {
                    RateLimiter::decrement($device, 600); // refused by the per-code lock: no PIN was tried
                    throw new RuleViolation('attendance_pin_locked', 'Too many wrong PINs. Try again in a minute.', 429);
                }
                $hash = $e?->getRawOriginal('pin_hash');
                if (! $hash || ! Hash::check((string) $data['pin'], $hash)) {
                    RateLimiter::hit($key, 60); // the device attempt was already reserved above
                    throw new RuleViolation('attendance_pin_invalid', 'Employee code or PIN is wrong.', 422);
                }
                RateLimiter::clear($key);
                RateLimiter::decrement($device, 600); // a correct PIN gives its reservation back (it never resets the counter)
            } else {
                $e = Employee::query()->where('user_id', $user->id)->where('business_id', $branch->business_id)->lockForUpdate()->first()
                    ?? throw new RuleViolation('employee_not_linked', 'Your login is not linked to an employee.', 422);
            }
            if ($e->employment_status !== 'active') {
                throw new RuleViolation('employee_not_active', 'This employee is not active.', 422);
            }
            if (! in_array($branch->id, $e->branchIds(), true)) {
                throw new RuleViolation('employee_not_at_branch', 'This employee is not assigned to this branch.', 422);
            }
            $open = AttendanceRecord::query()->where('employee_id', $e->id)->whereNull('clock_out_at')->first();
            if ($data['action'] === 'in') {
                if ($open) {
                    throw new RuleViolation('attendance_open', 'Already clocked in.', 409, ['attendance_id' => $open->id, 'branch_id' => $open->branch_id]);
                }
                $r = AttendanceRecord::create(['business_id' => $branch->business_id, 'branch_id' => $branch->id, 'employee_id' => $e->id,
                    'clock_in_at' => now(), 'source' => $byPin ? 'pin' : 'self', 'recorded_by' => $user->id]);
                Audit::record('attendance.clock_in', $r, null, ['employee_id' => $e->id, 'source' => $r->source], $branch->id);
            } else {
                if (! $open || $open->branch_id !== $branch->id) {
                    throw new RuleViolation('attendance_not_open', 'Not clocked in at this branch.', 409);
                }
                $open->clock_out_at = now()->max($open->clock_in_at->copy()->addSecond());
                $open->save();
                $r = $open;
                Audit::record('attendance.clock_out', $r, null, ['employee_id' => $e->id], $branch->id);
            }

            return [$r, $e];
        });

        return ApiResponse::ok(self::present(...$out), $data['action'] === 'in' ? 'Clocked in.' : 'Clocked out.');
    }

    public function index(Request $request, Branch $branch): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'attendance.manage', $branch);
        $data = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'employee_id' => ['nullable', 'uuid'], 'open' => ['nullable', 'boolean']]);
        $to = isset($data['to']) ? CarbonImmutable::parse($data['to']) : CarbonImmutable::now()->addDay();
        $from = isset($data['from']) ? CarbonImmutable::parse($data['from']) : $to->subDays(8);
        $rows = AttendanceRecord::query()->where('branch_id', $branch->id)
            ->when($request->boolean('open'), fn ($q) => $q->whereNull('clock_out_at'), fn ($q) => $q->where('clock_in_at', '>=', $from)->where('clock_in_at', '<', $to))
            ->when($data['employee_id'] ?? null, fn ($q, $id) => $q->where('employee_id', $id))->orderByDesc('clock_in_at')->limit(1000)->get();
        $names = Employee::query()->whereIn('id', $rows->pluck('employee_id')->unique())->get()->keyBy('id');

        return ApiResponse::ok($rows->map(fn ($r) => self::present($r, $names[$r->employee_id] ?? null))->all());
    }

    /** Manager adds a missed record (e.g. forgot to clock). Reason required. */
    public function store(Request $request, Branch $branch): JsonResponse
    {
        $user = $request->user();
        $this->access->authorizeBranch($user, 'attendance.manage', $branch);
        $data = $request->validate(['employee_id' => ['required', 'uuid'], 'clock_in_at' => ['required', 'date', 'before_or_equal:now'],
            'clock_out_at' => ['nullable', 'date', 'after:clock_in_at', 'before_or_equal:now'], 'reason' => ['required', 'string', 'min:3', 'max:500']]);
        $data = self::utc($data);
        $out = $this->write(function () use ($branch, $data, $user) {
            $e = $this->staff->atBranch($branch, $data['employee_id'], true);
            $this->guardOverlap($e->id, $data['clock_in_at'], $data['clock_out_at'] ?? null, null);
            $r = AttendanceRecord::create(['business_id' => $branch->business_id, 'branch_id' => $branch->id, 'employee_id' => $e->id,
                'clock_in_at' => $data['clock_in_at'], 'clock_out_at' => $data['clock_out_at'] ?? null, 'source' => 'manager',
                'recorded_by' => $user->id, 'edited_by' => $user->id, 'edit_reason' => $data['reason']]);
            Audit::record('attendance.created', $r, null, $r->only(['employee_id', 'clock_in_at', 'clock_out_at']) + ['reason' => $data['reason']], $branch->id);

            return [$r, $e];
        });

        return ApiResponse::ok(self::present(...$out), 'Attendance added.', 201);
    }

    /** Datetime casts drop the offset, so store clock times as UTC. */
    private static function utc(array $data): array
    {
        foreach (['clock_in_at', 'clock_out_at'] as $k) {
            if (isset($data[$k])) {
                $data[$k] = CarbonImmutable::parse($data[$k])->utc();
            }
        }

        return $data;
    }

    /** Manager correction of times. Reason required; old and new values are audited. */
    public function update(Request $request, Branch $branch, string $record): JsonResponse
    {
        $user = $request->user();
        $this->access->authorizeBranch($user, 'attendance.manage', $branch);
        $data = $request->validate(['clock_in_at' => ['sometimes', 'date', 'before_or_equal:now'], 'clock_out_at' => ['sometimes', 'nullable', 'date', 'before_or_equal:now'],
            'reason' => ['required', 'string', 'min:3', 'max:500']]);
        $data = self::utc($data);
        $out = $this->write(function () use ($branch, $data, $user, $record) {
            $r = AttendanceRecord::query()->where('branch_id', $branch->id)->lockForUpdate()->findOrFail($record);
            $e = Employee::query()->lockForUpdate()->findOrFail($r->employee_id);
            $old = $r->only(['clock_in_at', 'clock_out_at']);
            $r->fill(array_intersect_key($data, array_flip(['clock_in_at', 'clock_out_at'])));
            if ($r->clock_out_at && $r->clock_out_at <= $r->clock_in_at) {
                throw new RuleViolation('attendance_invalid_times', 'Clock-out must be after clock-in.', 422);
            }
            $this->guardOverlap($e->id, $r->clock_in_at, $r->clock_out_at, $r->id);
            $r->edited_by = $user->id;
            $r->edit_reason = $data['reason'];
            $r->save();
            Audit::record('attendance.edited', $r, $old, $r->only(['clock_in_at', 'clock_out_at']) + ['reason' => $data['reason']], $branch->id);

            return [$r, $e];
        });

        return ApiResponse::ok(self::present(...$out), 'Attendance updated.');
    }

    public function timesheet(Request $request, Branch $branch): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'attendance.manage', $branch);
        [$from, $to] = self::period($request);

        return ApiResponse::ok(['rows' => $this->staff->timesheet($branch, $from, $to)], 'OK', 200,
            ['from' => $from->toDateString(), 'to' => $to->subDay()->toDateString(), 'timezone' => $branch->timezone,
                'definition' => 'Attendance (by clock-in, branch local date) matched to the overlapping rota shift. Late = clock-in more than '
                    .config('rms.staff.late_grace_minutes').' minutes after the scheduled start; overtime = worked minutes beyond the scheduled length.']);
    }

    /** from/to (Y-m-d, inclusive, branch-local midnight boundaries, max 62 days). @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    public static function period(Request $request, ?string $tz = null): array
    {
        $data = $request->validate(['from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from']]);
        $tz ??= $request->route('branch')?->timezone ?: config('rms.default_timezone', 'Asia/Colombo');
        $from = CarbonImmutable::parse($data['from'], $tz)->startOfDay();
        $to = CarbonImmutable::parse($data['to'], $tz)->startOfDay()->addDay();
        if ($from->diffInDays($to) > 62) {
            throw new RuleViolation('range_too_large', 'At most 62 days.', 422);
        }

        return [$from->utc(), $to->utc()];
    }

    public static function present(AttendanceRecord $r, ?Employee $e): array
    {
        $in = $r->clock_in_at;

        return ['id' => $r->id, 'branch_id' => $r->branch_id, 'employee_id' => $r->employee_id, 'employee_name' => $e?->name(),
            'clock_in_at' => $in->toIso8601String(), 'clock_out_at' => $r->clock_out_at?->toIso8601String(), 'source' => $r->source,
            'worked_minutes' => $r->clock_out_at ? (int) $in->diffInMinutes($r->clock_out_at) : null,
            'stale_open' => $r->clock_out_at === null && $in->diffInHours(now()) >= AttendanceRecord::STALE_HOURS,
            'edited' => $r->edited_by !== null, 'edit_reason' => $r->edit_reason];
    }

    private function write(callable $fn): array
    {
        try {
            return DB::connection('tenant')->transaction($fn);
        } catch (QueryException $e) {
            if ($e->getCode() === '23505') {
                throw new RuleViolation('attendance_open', 'This employee already has an open clock-in.', 409);
            }
            throw $e;
        }
    }

    /** Records for one employee never overlap (an open record runs until now). */
    private function guardOverlap(string $employeeId, $in, $out, ?string $selfId): void
    {
        $in = CarbonImmutable::parse($in);
        $out = $out ? CarbonImmutable::parse($out) : null;
        $clash = AttendanceRecord::query()->where('employee_id', $employeeId)->when($selfId, fn ($q) => $q->where('id', '<>', $selfId))
            ->where(fn ($q) => $q->whereNull('clock_out_at')->orWhere('clock_out_at', '>', $in))
            ->when($out, fn ($q) => $q->where('clock_in_at', '<', $out))->exists();
        if ($clash) {
            throw new RuleViolation('attendance_overlap', 'This overlaps another attendance record for the employee.', 409);
        }
    }
}
