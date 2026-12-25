<?php

namespace App\Modules\Staff;

use App\Core\Audit\Audit;
use App\Core\Authorization\Access;
use App\Core\Http\ApiResponse;
use App\Core\Http\RuleViolation;
use App\Modules\Business\Branch;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Employees (docs/m12-spec.md §b, decision 5). Writes need staff.manage at every branch the employee is (or will be) assigned to. */
class EmployeeController
{
    public function __construct(private Access $access, private StaffService $staff) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['branch_id' => ['nullable', 'uuid'], 'status' => ['nullable', Rule::in(Employee::STATUSES)], 'q' => ['nullable', 'string', 'max:100']]);
        $user = $request->user();
        $rows = $this->staff->visible($user, 'staff.manage')
            ->when($data['branch_id'] ?? null, fn ($q, $b) => $q->whereExists(fn ($e) => $e->from('employee_branches as eb')->whereColumn('eb.employee_id', 'employees.id')->where('eb.branch_id', $b)))
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('employment_status', $s))
            ->when($data['q'] ?? null, fn ($q, $s) => $q->where(fn ($w) => $w->where('first_name', 'ilike', "%{$s}%")->orWhere('last_name', 'ilike', "%{$s}%")->orWhere('employee_code', 'ilike', "%{$s}%")))
            ->orderBy('employee_code')->limit(500)->get();

        return ApiResponse::ok($rows->map(fn ($e) => $this->present($request, $e))->all());
    }

    public function show(Request $request, string $employee): JsonResponse
    {
        return ApiResponse::ok($this->present($request, $this->staff->find($request->user(), 'staff.manage', $employee)));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules(true));
        $branches = $this->branches($request, $data['branch_ids']);
        $businessId = $branches->first()->business_id;
        $this->guardRate($request, $data, $branches->pluck('id')->all(), $businessId);

        $e = DB::connection('tenant')->transaction(function () use ($request, $data, $branches, $businessId) {
            $this->guardUser($data['user_id'] ?? null, null);
            $this->guardCode($businessId, $data['employee_code'], null);
            $e = Employee::create(array_intersect_key($data, array_flip(['user_id', 'employee_code', 'first_name', 'last_name', 'job_title', 'phone', 'hourly_rate', 'employment_status']))
                + ['business_id' => $businessId, 'nic_encrypted' => $data['nic'] ?? null, 'created_by' => $request->user()->id]);
            $this->syncBranches($e, $branches->pluck('id')->all());
            Audit::record('employee.created', $e, null, ['employee_code' => $e->employee_code, 'branch_ids' => $branches->pluck('id')->all(), 'nic_set' => isset($data['nic'])]);

            return $e;
        });

        return ApiResponse::ok($this->present($request, $e->fresh()), 'Employee created.', 201);
    }

    public function update(Request $request, string $employee): JsonResponse
    {
        $data = $request->validate($this->rules(false));
        $user = $request->user();
        $e = DB::connection('tenant')->transaction(function () use ($request, $data, $user, $employee) {
            $e = $this->staff->find($user, 'staff.manage', $employee, true);
            $this->authorizeAll($request, $e->branchIds());
            $newBranches = null;
            if (array_key_exists('branch_ids', $data)) {
                $newBranches = $this->branches($request, $data['branch_ids']);
                if ($newBranches->contains(fn ($b) => $b->business_id !== $e->business_id)) {
                    throw new RuleViolation('branch_other_business', 'All branches must belong to the employee\'s business.', 422);
                }
            }
            if (array_key_exists('hourly_rate', $data)) {
                $this->guardRate($request, $data, $newBranches?->pluck('id')->all() ?? $e->branchIds(), $e->business_id);
            }
            if (array_key_exists('user_id', $data)) {
                $this->guardUser($data['user_id'], $e->id);
            }
            if (isset($data['employee_code'])) {
                $this->guardCode($e->business_id, $data['employee_code'], $e->id);
            }
            $e->fill(array_intersect_key($data, array_flip(['user_id', 'employee_code', 'first_name', 'last_name', 'job_title', 'phone', 'hourly_rate', 'employment_status'])));
            if (array_key_exists('nic', $data)) {
                $e->nic_encrypted = $data['nic'];
            }
            $fields = array_values(array_diff(array_keys($e->getDirty()), ['nic_encrypted']));
            $nicChanged = $e->isDirty('nic_encrypted');
            $e->save();
            if ($newBranches !== null) {
                $this->syncBranches($e, $newBranches->pluck('id')->all());
            }
            Audit::record('employee.updated', $e, null, ['fields' => $fields, 'nic_changed' => $nicChanged, 'branch_ids' => $newBranches?->pluck('id')->all()]);

            return $e;
        });

        return ApiResponse::ok($this->present($request, $e->fresh()), 'Employee updated.');
    }

    /** Set (4–6 digits) or clear (pin: null) the clock-in PIN. The value is hashed and never logged. */
    public function pin(Request $request, string $employee): JsonResponse
    {
        $data = $request->validate(['pin' => ['present', 'nullable', 'string', 'regex:/^\d{4,6}$/']]);
        $e = DB::connection('tenant')->transaction(function () use ($request, $data, $employee) {
            $e = $this->staff->find($request->user(), 'staff.manage', $employee, true);
            $this->authorizeAll($request, $e->branchIds());
            $e->pin_hash = $data['pin'];
            $e->save();
            Audit::record($data['pin'] === null ? 'employee.pin_cleared' : 'employee.pin_set', $e);

            return $e;
        });

        return ApiResponse::ok($this->present($request, $e), $data['pin'] === null ? 'PIN cleared.' : 'PIN set.');
    }

    public function present(Request $request, Employee $e): array
    {
        $pay = $this->staff->canSeePay($request->user(), $e);

        return ['id' => $e->id, 'business_id' => $e->business_id, 'user_id' => $e->user_id, 'employee_code' => $e->employee_code,
            'first_name' => $e->first_name, 'last_name' => $e->last_name, 'name' => $e->name(), 'job_title' => $e->job_title, 'phone' => $e->phone,
            'nic_masked' => $e->maskedNic(), 'employment_status' => $e->employment_status, 'has_pin' => $e->getRawOriginal('pin_hash') !== null,
            'branch_ids' => $e->branchIds(), 'hourly_rate' => $pay ? $e->hourly_rate : null, 'pay_visible' => $pay,
            'created_at' => $e->created_at?->toIso8601String(), 'updated_at' => $e->updated_at?->toIso8601String()];
    }

    private function rules(bool $create): array
    {
        $req = $create ? 'required' : 'sometimes';

        return [
            'employee_code' => [$req, 'string', 'max:20', 'regex:/^[A-Za-z0-9._-]+$/'], 'first_name' => [$req, 'string', 'max:80'],
            'last_name' => ['sometimes', 'nullable', 'string', 'max:80'], 'job_title' => ['sometimes', 'nullable', 'string', 'max:80'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30'], 'nic' => ['sometimes', 'nullable', 'string', 'regex:/^(\d{9}[VvXx]|\d{12})$/'],
            'hourly_rate' => ['sometimes', 'nullable', 'decimal:0,2', 'min:0', 'max:9999999999'],
            'employment_status' => ['sometimes', Rule::in(Employee::STATUSES)], 'user_id' => ['sometimes', 'nullable', 'uuid'],
            'branch_ids' => [$req, 'array', 'min:1', 'max:100'], 'branch_ids.*' => ['uuid', 'distinct'],
        ];
    }

    private function branches(Request $request, array $ids)
    {
        $branches = Branch::query()->whereIn('id', $ids)->get();
        if ($branches->count() !== count($ids)) {
            throw new RuleViolation('branch_not_found', 'A branch was not found.', 422);
        }
        if ($branches->pluck('business_id')->unique()->count() > 1) {
            throw new RuleViolation('branch_other_business', 'All branches must belong to one business.', 422);
        }
        $this->authorizeAll($request, $ids);

        return $branches;
    }

    private function authorizeAll(Request $request, array $branchIds): void
    {
        if (array_diff($branchIds, $this->access->branchIds($request->user(), 'staff.manage'))) {
            throw new AuthorizationException;
        }
    }

    private function guardRate(Request $request, array $data, array $branchIds, string $businessId): void
    {
        if (! array_key_exists('hourly_rate', $data)) {
            return;
        }
        $user = $request->user();
        if (! $this->access->allows($user, 'staff.pay.view', $businessId) && array_diff($branchIds, $this->access->branchIds($user, 'staff.pay.view'))) {
            throw new AuthorizationException;
        }
    }

    private function guardUser(?string $userId, ?string $selfId): void
    {
        if ($userId === null) {
            return;
        }
        if (! DB::connection('tenant')->table('users')->where('id', $userId)->exists()) {
            throw new RuleViolation('user_not_found', 'That login was not found.', 422);
        }
        if (Employee::query()->where('user_id', $userId)->when($selfId, fn ($q) => $q->where('id', '<>', $selfId))->exists()) {
            throw new RuleViolation('user_already_linked', 'That login is already linked to another employee.', 409);
        }
    }

    private function guardCode(string $businessId, string $code, ?string $selfId): void
    {
        if (Employee::query()->where('business_id', $businessId)->where('employee_code', $code)->when($selfId, fn ($q) => $q->where('id', '<>', $selfId))->exists()) {
            throw new RuleViolation('employee_code_taken', 'That employee code is already used.', 409);
        }
    }

    private function syncBranches(Employee $e, array $ids): void
    {
        $db = DB::connection('tenant');
        $db->table('employee_branches')->where('employee_id', $e->id)->whereNotIn('branch_id', $ids)->delete();
        foreach ($ids as $id) {
            $db->table('employee_branches')->insertOrIgnore(['employee_id' => $e->id, 'branch_id' => $id, 'business_id' => $e->business_id]);
        }
    }
}
