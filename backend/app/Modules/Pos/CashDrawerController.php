<?php

namespace App\Modules\Pos;

use App\Core\Audit\Audit;
use App\Core\Http\ApiResponse;
use App\Modules\Business\Branch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Branch cash drawers (docs/m10-spec.md §1). Read with pos.shift, edit with branches.manage. Never deleted: deactivate. */
class CashDrawerController
{
    public function __construct(private PosService $pos) {}

    public function index(Request $request, Branch $branch): JsonResponse
    {
        $this->pos->authorize($request->user(), 'pos.shift', $branch);
        $open = Shift::query()->where('branch_id', $branch->id)->where('status', Shift::OPEN)->pluck('user_id', 'cash_drawer_id');

        return ApiResponse::ok(CashDrawer::query()->where('branch_id', $branch->id)->orderBy('name')->get()
            ->map(fn (CashDrawer $d) => $this->row($d) + ['in_use' => $open->has($d->id)])->all());
    }

    public function store(Request $request, Branch $branch): JsonResponse
    {
        $this->pos->authorize($request->user(), 'branches.manage', $branch);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60', Rule::unique('tenant.cash_drawers')->where('branch_id', $branch->id)],
            'active' => ['sometimes', 'boolean'],
        ]);
        $drawer = CashDrawer::create(['branch_id' => $branch->id, 'name' => $data['name'], 'active' => $data['active'] ?? true]);
        Audit::created($drawer, $branch->id);

        return ApiResponse::ok($this->row($drawer->refresh()), 'Cash drawer created', 201);
    }

    public function update(Request $request, Branch $branch, string $drawer): JsonResponse
    {
        $this->pos->authorize($request->user(), 'branches.manage', $branch);
        $model = CashDrawer::query()->where('branch_id', $branch->id)->findOrFail($drawer);
        $model->fill($request->validate([
            'name' => ['sometimes', 'string', 'max:60', Rule::unique('tenant.cash_drawers')->where('branch_id', $branch->id)->ignore($model->id)],
            'active' => ['sometimes', 'boolean'],
        ]));
        Audit::saveWithTrail($model, $branch->id);

        return ApiResponse::ok($this->row($model), 'Cash drawer updated');
    }

    private function row(CashDrawer $d): array
    {
        return ['id' => $d->id, 'branch_id' => $d->branch_id, 'name' => $d->name, 'active' => $d->active];
    }
}
