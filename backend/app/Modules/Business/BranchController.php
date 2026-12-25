<?php

namespace App\Modules\Business;

use App\Core\Audit\Audit;
use App\Core\Authorization\Access;
use App\Core\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class BranchController
{
    public function __construct(private Access $access) {}

    public function index(Request $request): JsonResponse
    {
        $finance = $this->access->branchIds($request->user(), 'finance.close');

        return ApiResponse::ok(Branch::query()
            ->whereIn('id', $this->access->branchIds($request->user(), 'branches.view'))
            ->orderBy('name')->get()->map(fn (Branch $b) => self::withFinance($b, in_array($b->id, $finance, true))));
    }

    public function show(Request $request, Branch $branch): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'branches.view', $branch);

        return ApiResponse::ok(self::withFinance($branch, $this->access->allows($request->user(), 'finance.close', $branch->business_id, $branch->id)));
    }

    /** M12c (docs/m12-spec.md §c): expense approval limit, decimal string, only to holders of finance.close at that branch; null otherwise. */
    private static function withFinance(Branch $branch, bool $canSee): array
    {
        return $branch->toArray() + ['expense_approval_threshold' => $canSee ? (string) $branch->expense_approval_threshold : null];
    }

    public function store(Request $request): JsonResponse
    {
        $business = Business::query()->findOrFail($request->validate(['business_id' => ['required', 'uuid']])['business_id']);
        $this->access->authorize($request->user(), 'branches.manage', $business->id);
        $data = $request->validate($this->rules($business->id, null));

        $branch = DB::connection('tenant')->transaction(function () use ($business, $data) {
            $branch = Branch::create($data + [
                'business_id' => $business->id,
                'timezone' => $business->timezone,
                'currency' => $business->base_currency,
            ]);
            Audit::created($branch, $branch->id);

            return $branch;
        });

        return ApiResponse::ok($branch->refresh(), 'Branch created', 201);
    }

    public function update(Request $request, Branch $branch): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'branches.manage', $branch);
        $branch->fill($request->validate($this->rules($branch->business_id, $branch)));
        Audit::saveWithTrail($branch, $branch->id);

        return ApiResponse::ok($branch, 'Branch updated');
    }

    private function rules(string $businessId, ?Branch $branch): array
    {
        $required = $branch ? 'sometimes' : 'required';

        return [
            'name' => [$required, 'string', 'max:150'],
            'branch_code' => [$required, 'alpha_dash', 'max:20', Rule::unique('tenant.branches')->where('business_id', $businessId)->ignore($branch?->id)],
            'address' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:255'],
            'status' => ['sometimes', Rule::in(['active', 'inactive'])],
            'cash_variance_threshold' => ['sometimes', 'numeric', 'min:0', 'max:9999999999.99', 'decimal:0,2'], // M10 H2
            'count_approval_threshold' => ['sometimes', 'numeric', 'min:0', 'max:9999999999.99', 'decimal:0,2'], // M11a
            'po_approval_threshold' => ['sometimes', 'numeric', 'min:0', 'max:9999999999.99', 'decimal:0,2'], // M11c decision 8
            'reservation_default_minutes' => ['sometimes', 'integer', 'between:15,720'], // M13a decision 1
        ];
    }
}
