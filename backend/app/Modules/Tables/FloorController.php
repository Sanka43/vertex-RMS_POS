<?php

namespace App\Modules\Tables;

use App\Core\Audit\Audit;
use App\Core\Authorization\Access;
use App\Core\Http\ApiResponse;
use App\Core\Http\RuleViolation;
use App\Modules\Business\Branch;
use App\Modules\Menu\MenuScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FloorController
{
    public function __construct(private Access $access) {}

    /** Not paginated: a branch has few floors. */
    public function index(Request $request, Branch $branch): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'tables.view', $branch);
        $floors = Floor::query()->where('branch_id', $branch->id)
            ->unless($request->boolean('include_archived') && $this->access->allows($request->user(), 'tables.manage', $branch->business_id, $branch->id), fn ($q) => $q->whereNull('archived_at'))
            ->withCount(['tables as table_count' => fn ($q) => $q->whereNull('archived_at')])
            ->orderBy('sort_order')->orderBy('name')->get();

        return ApiResponse::ok($floors, meta: ['total' => $floors->count()]);
    }

    public function store(Request $request, Branch $branch): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'tables.manage', $branch);
        $data = $request->validate($this->rules($branch, null));

        $floor = DB::connection('tenant')->transaction(function () use ($branch, $data) {
            $floor = Floor::create($data + ['branch_id' => $branch->id]);
            Audit::created($floor, $branch->id);

            return $floor;
        });

        return ApiResponse::ok($this->present($floor), 'Floor created', 201);
    }

    public function update(Request $request, Branch $branch, string $floor): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'tables.manage', $branch);
        $floor = Floor::query()->where('branch_id', $branch->id)->findOrFail($floor);
        $floor->fill($request->validate($this->rules($branch, $floor)));
        Audit::saveWithTrail($floor, $branch->id);

        return ApiResponse::ok($this->present($floor), 'Floor updated');
    }

    public function archive(Request $request, Branch $branch, string $floor): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'tables.manage', $branch);
        $floor = Floor::query()->where('branch_id', $branch->id)->findOrFail($floor);

        if ($floor->tables()->whereNull('archived_at')->exists()) {
            throw new RuleViolation('floor_has_tables', 'Archive the tables on this floor first.');
        }

        $floor->archived_at ??= now();
        Audit::saveWithTrail($floor, $branch->id);

        return ApiResponse::ok($this->present($floor), 'Floor archived');
    }

    public function restore(Request $request, Branch $branch, string $floor): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'tables.manage', $branch);
        $floor = Floor::query()->where('branch_id', $branch->id)->findOrFail($floor);

        // Names are unique among live floors only, so a restore can collide.
        if ($floor->archived_at !== null && Floor::query()->where('branch_id', $branch->id)->whereNull('archived_at')
            ->whereRaw('lower(name) = lower(?)', [$floor->name])->exists()) {
            throw ValidationException::withMessages(['name' => 'Another floor already uses this name.']);
        }

        $floor->archived_at = null;
        Audit::saveWithTrail($floor, $branch->id);

        return ApiResponse::ok($this->present($floor), 'Floor restored');
    }

    private function present(Floor $floor): Floor
    {
        return $floor->refresh()->loadCount(['tables as table_count' => fn ($q) => $q->whereNull('archived_at')]);
    }

    private function rules(Branch $branch, ?Floor $floor): array
    {
        $required = $floor ? 'sometimes' : 'required';

        return [
            'name' => [$required, 'string', 'max:60', MenuScope::uniqueCi('floors', 'name', ['branch_id' => $branch->id], $floor?->id, activeOnly: true)],
            'sort_order' => ['sometimes', 'integer', 'between:0,9999'],
        ];
    }
}
