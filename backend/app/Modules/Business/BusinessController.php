<?php

namespace App\Modules\Business;

use App\Core\Audit\Audit;
use App\Core\Authorization\Access;
use App\Core\Http\ApiResponse;
use App\Modules\Inventory\DefaultUnits;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class BusinessController
{
    public function __construct(private Access $access) {}

    public function index(Request $request): JsonResponse
    {
        $grants = $this->access->grants($request->user())->where('permission_code', 'business.view');

        return ApiResponse::ok(Business::query()
            ->unless($grants->contains(fn ($g) => $g->business_id === null), fn ($q) => $q->whereIn('id', $grants->pluck('business_id')->unique()->all()))
            ->orderBy('name')->get());
    }

    public function store(Request $request): JsonResponse
    {
        $this->access->authorize($request->user(), 'business.manage');
        $data = $request->validate($this->rules(null));

        $business = DB::connection('tenant')->transaction(function () use ($data) {
            $business = Business::create($data);
            DefaultUnits::seed($business->id);
            DefaultUnits::seedConversions($business->id);
            Audit::created($business);

            return $business;
        });

        return ApiResponse::ok($business->refresh(), 'Business created', 201);
    }

    public function update(Request $request, Business $business): JsonResponse
    {
        $this->access->authorize($request->user(), 'business.manage', $business->id);
        $business->fill($request->validate($this->rules($business)));
        Audit::saveWithTrail($business);

        return ApiResponse::ok($business, 'Business updated');
    }

    private function rules(?Business $business): array
    {
        $required = $business ? 'sometimes' : 'required';

        return [
            'name' => [$required, 'string', 'max:150'],
            'business_code' => [$required, 'alpha_dash', 'max:20', Rule::unique('tenant.businesses')->ignore($business?->id)],
            'legal_name' => ['nullable', 'string', 'max:200'],
            'registration_number' => ['nullable', 'string', 'max:60'],
            'status' => ['sometimes', Rule::in(['active', 'inactive'])],
        ];
    }
}
