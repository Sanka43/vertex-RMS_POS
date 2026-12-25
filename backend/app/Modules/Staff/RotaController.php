<?php

namespace App\Modules\Staff;

use App\Core\Audit\Audit;
use App\Core\Authorization\Access;
use App\Core\Http\ApiResponse;
use App\Core\Http\RuleViolation;
use App\Modules\Business\Branch;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Rota (docs/m12-spec.md §b, decision 6). Overlapping shifts for one employee are refused with 409 rota_overlap. */
class RotaController
{
    public function __construct(private Access $access, private StaffService $staff) {}

    public function index(Request $request, Branch $branch): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'rota.manage', $branch);
        $data = $request->validate(['from' => ['required', 'date'], 'to' => ['required', 'date', 'after_or_equal:from'], 'employee_id' => ['nullable', 'uuid']]);
        [$from, $to] = self::range($branch, $data['from'], $data['to']);
        $rows = RotaShift::query()->where('branch_id', $branch->id)->where('ends_at', '>', $from)->where('starts_at', '<', $to)
            ->when($data['employee_id'] ?? null, fn ($q, $id) => $q->where('employee_id', $id))->orderBy('starts_at')->get();
        $names = Employee::query()->whereIn('id', $rows->pluck('employee_id')->unique())->get()->keyBy('id');

        // M13a decision 8: the grid renders in the branch's zone, not the browser's.
        return ApiResponse::ok($rows->map(fn ($s) => self::present($s, $names[$s->employee_id] ?? null))->all(), meta: ['branch_timezone' => self::timezone($branch)]);
    }

    public function store(Request $request, Branch $branch): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'rota.manage', $branch);
        $data = self::utc($request->validate($this->rules(true)));
        $s = DB::connection('tenant')->transaction(function () use ($request, $branch, $data) {
            $e = $this->staff->atBranch($branch, $data['employee_id'], true);
            if ($e->employment_status === 'terminated') {
                throw new RuleViolation('employee_terminated', 'This employee is terminated.', 422);
            }
            $this->guardOverlap($e->id, $data['starts_at'], $data['ends_at'], null);
            $s = RotaShift::create(['business_id' => $branch->business_id, 'branch_id' => $branch->id, 'employee_id' => $e->id,
                'starts_at' => $data['starts_at'], 'ends_at' => $data['ends_at'], 'role' => $data['role'] ?? null,
                'published' => $data['published'] ?? false, 'created_by' => $request->user()->id]);
            Audit::record('rota.created', $s, null, $s->only(['employee_id', 'starts_at', 'ends_at', 'role', 'published']), $branch->id);

            return [$s, $e];
        });

        return ApiResponse::ok(self::present(...$s), 'Shift added.', 201);
    }

    public function update(Request $request, Branch $branch, string $shift): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'rota.manage', $branch);
        $data = self::utc($request->validate($this->rules(false)));
        $out = DB::connection('tenant')->transaction(function () use ($branch, $data, $shift) {
            $s = RotaShift::query()->where('branch_id', $branch->id)->findOrFail($shift);
            $e = $this->staff->atBranch($branch, $data['employee_id'] ?? $s->employee_id, true);
            $old = $s->only(['employee_id', 'starts_at', 'ends_at', 'role', 'published']);
            $s->fill(['employee_id' => $e->id] + array_intersect_key($data, array_flip(['starts_at', 'ends_at', 'role', 'published'])));
            if ($s->ends_at <= $s->starts_at) {
                throw new RuleViolation('rota_invalid_times', 'The end must be after the start.', 422);
            }
            $this->guardOverlap($e->id, $s->starts_at, $s->ends_at, $s->id);
            $s->save();
            Audit::record('rota.updated', $s, $old, $s->only(['employee_id', 'starts_at', 'ends_at', 'role', 'published']), $branch->id);

            return [$s, $e];
        });

        return ApiResponse::ok(self::present(...$out), 'Shift updated.');
    }

    public function destroy(Request $request, Branch $branch, string $shift): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'rota.manage', $branch);
        $s = RotaShift::query()->where('branch_id', $branch->id)->findOrFail($shift);
        Audit::record('rota.deleted', $s, $s->only(['employee_id', 'starts_at', 'ends_at']), null, $branch->id);
        $s->delete();

        return ApiResponse::ok(null, 'Shift removed.');
    }

    /**
     * from/to are calendar days at the branch: [from 00:00, to + 1 day 00:00) in the branch timezone, as UTC (same as AttendanceController::period).
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private static function timezone(Branch $branch): string
    {
        return $branch->timezone ?: config('rms.default_timezone', 'Asia/Colombo');
    }

    private static function range(Branch $branch, string $from, string $to): array
    {
        $tz = self::timezone($branch);
        $f = CarbonImmutable::parse(substr($from, 0, 10), $tz)->startOfDay();
        $t = CarbonImmutable::parse(substr($to, 0, 10), $tz)->startOfDay()->addDay();
        if ($f->diffInDays($t) > 62) {
            throw new RuleViolation('range_too_large', 'The rota covers at most 62 days per request.', 422);
        }

        return [$f->utc(), $t->utc()];
    }

    /** Publish (or unpublish) every shift starting on the branch-local days from..to (inclusive). */
    public function publish(Request $request, Branch $branch): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'rota.manage', $branch);
        $data = $request->validate(['from' => ['required', 'date'], 'to' => ['required', 'date', 'after_or_equal:from'], 'published' => ['sometimes', 'boolean']]);
        $flag = $data['published'] ?? true;
        [$from, $to] = self::range($branch, $data['from'], $data['to']);
        $n = RotaShift::query()->where('branch_id', $branch->id)->where('starts_at', '>=', $from)->where('starts_at', '<', $to)
            ->where('published', '<>', $flag)->update(['published' => $flag, 'updated_at' => now()]);
        Audit::record($flag ? 'rota.published' : 'rota.unpublished', $branch, null, ['from' => $data['from'], 'to' => $data['to'], 'count' => $n], $branch->id);

        return ApiResponse::ok(['updated' => $n], $flag ? 'Rota published.' : 'Rota unpublished.');
    }

    public static function present(RotaShift $s, ?Employee $e): array
    {
        return ['id' => $s->id, 'branch_id' => $s->branch_id, 'employee_id' => $s->employee_id, 'employee_name' => $e?->name(),
            'starts_at' => $s->starts_at->toIso8601String(), 'ends_at' => $s->ends_at->toIso8601String(), 'role' => $s->role, 'published' => $s->published];
    }

    /** Datetime casts drop the offset, so store shift times as UTC. */
    private static function utc(array $data): array
    {
        foreach (['starts_at', 'ends_at'] as $k) {
            if (isset($data[$k])) {
                $data[$k] = CarbonImmutable::parse($data[$k])->utc();
            }
        }

        return $data;
    }

    private function rules(bool $create): array
    {
        $req = $create ? 'required' : 'sometimes';

        return ['employee_id' => [$req, 'uuid'], 'starts_at' => [$req, 'date'], 'ends_at' => [$req, 'date', ...($create ? ['after:starts_at'] : [])],
            'role' => ['sometimes', 'nullable', 'string', 'max:40'], 'published' => ['sometimes', 'boolean']];
    }

    /** Caller holds the employee row lock, so two writers for one employee are serialised. Across all branches. */
    private function guardOverlap(string $employeeId, $start, $end, ?string $selfId): void
    {
        $start = CarbonImmutable::parse($start);
        $end = CarbonImmutable::parse($end);
        if ($end->gt($start->addHours(24))) {
            throw new RuleViolation('rota_too_long', 'A shift can be at most 24 hours.', 422);
        }
        $clash = RotaShift::query()->where('employee_id', $employeeId)->where('starts_at', '<', $end)->where('ends_at', '>', $start)
            ->when($selfId, fn ($q) => $q->where('id', '<>', $selfId))->first();
        if ($clash) {
            throw new RuleViolation('rota_overlap', 'This employee already has a shift at that time.', 409, ['shift_id' => $clash->id]);
        }
    }
}
