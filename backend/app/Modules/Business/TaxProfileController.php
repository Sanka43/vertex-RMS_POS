<?php

namespace App\Modules\Business;

use App\Core\Audit\Audit;
use App\Core\Authorization\Access;
use App\Core\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class TaxProfileController
{
    public function __construct(private Access $access) {}

    public function index(Request $request, Branch $branch): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'branches.view', $branch);

        return ApiResponse::ok($branch->taxProfiles()->orderBy('tax_name')->get());
    }

    public function store(Request $request, Branch $branch): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'tax.manage', $branch);
        $data = $request->validate($this->rules(false));

        $profile = DB::connection('tenant')->transaction(function () use ($branch, $data) {
            $profile = $branch->taxProfiles()->create($data);
            Audit::created($profile, $branch->id);

            return $profile;
        });

        return ApiResponse::ok($profile->refresh(), 'Tax profile created', 201);
    }

    public function update(Request $request, Branch $branch, string $taxProfile): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'tax.manage', $branch);
        $profile = $branch->taxProfiles()->findOrFail($taxProfile); // must belong to this branch
        $profile->fill($request->validate($this->rules(true)));
        Audit::saveWithTrail($profile, $branch->id);

        return ApiResponse::ok($profile, 'Tax profile updated');
    }

    private function rules(bool $partial): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return [
            'tax_name' => [$required, 'string', 'max:60'],
            'rate' => [$required, 'numeric', 'between:0,100', 'decimal:0,4'],
            'tax_type' => ['sometimes', Rule::in(['tax', 'service_charge'])],
            'is_inclusive' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
