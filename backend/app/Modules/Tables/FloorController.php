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
use Illuminate\Validation\Rule;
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

    /**
     * M10c c5 (docs/m10c-spec.md §c5): save the floor plan in one all-or-nothing transaction.
     * Ids not sent keep their position. Overlap uses bounding boxes; 90/270 rotation swaps width and height.
     */
    public function layout(Request $request, Branch $branch, string $floor): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'tables.manage', $branch);
        $floor = Floor::query()->where('branch_id', $branch->id)->whereNull('archived_at')->findOrFail($floor);
        $data = $request->validate([
            'tables' => ['present', 'array', 'max:200'],
            'tables.*.id' => ['required', 'uuid', 'distinct'],
            'tables.*.pos_x' => ['present', 'nullable', 'integer'],
            'tables.*.pos_y' => ['present', 'nullable', 'integer'],
            'tables.*.width' => ['present', 'nullable', 'integer'],
            'tables.*.height' => ['present', 'nullable', 'integer'],
            'tables.*.shape' => ['required', Rule::in(DiningTable::SHAPES)],
            'tables.*.rotation' => ['required', 'integer', Rule::in(DiningTable::ROTATIONS)],
        ]);
        $input = collect($data['tables'])->keyBy('id');

        $tables = DB::connection('tenant')->transaction(function () use ($branch, $floor, $input) {
            $rows = DiningTable::query()->where('branch_id', $branch->id)->where('floor_id', $floor->id)
                ->whereNull('archived_at')->whereIn('id', $input->keys())->lockForUpdate()->get()->keyBy('id');
            if ($rows->count() !== $input->count()) {
                throw new RuleViolation('table_not_on_floor', 'Every table must be a live table on this floor.');
            }

            foreach ($input as $id => $t) {
                $placed = array_filter([$t['pos_x'], $t['pos_y'], $t['width'], $t['height']], fn ($v) => $v !== null);
                if (count($placed) === 0) {
                    $rows[$id]->fill(['pos_x' => null, 'pos_y' => null, 'width' => null, 'height' => null, 'shape' => $t['shape'], 'rotation' => $t['rotation']]);

                    continue;
                }
                [$w, $h] = in_array($t['rotation'], [90, 270], true) ? [$t['height'], $t['width']] : [$t['width'], $t['height']];
                if (count($placed) !== 4 || $t['width'] < 2 || $t['width'] > 30 || $t['height'] < 2 || $t['height'] > 30
                    || $t['pos_x'] < 0 || $t['pos_y'] < 0 || $t['pos_x'] + $w > 100 || $t['pos_y'] + $h > 100) {
                    throw new RuleViolation('layout_out_of_bounds', "Table {$rows[$id]->code} is outside the floor.");
                }
                $rows[$id]->fill(collect($t)->except('id')->all());
            }

            // Overlap is checked against the final floor, including placed tables that were not sent.
            $all = DiningTable::query()->where('branch_id', $branch->id)->where('floor_id', $floor->id)->whereNull('archived_at')->whereNotIn('id', $input->keys())
                ->whereNotNull('pos_x')->get()->concat($rows->values());
            $boxes = $all->filter(fn ($t) => $t->pos_x !== null)->map(function ($t) {
                [$w, $h] = in_array($t->rotation, [90, 270], true) ? [$t->height, $t->width] : [$t->width, $t->height];

                return [$t->code, $t->pos_x, $t->pos_y, $t->pos_x + $w, $t->pos_y + $h];
            })->values();
            foreach ($boxes as $i => $a) {
                foreach ($boxes->slice($i + 1) as $b) {
                    if ($a[1] < $b[3] && $b[1] < $a[3] && $a[2] < $b[4] && $b[2] < $a[4]) {
                        throw new RuleViolation('layout_overlap', "Tables {$a[0]} and {$b[0]} overlap.");
                    }
                }
            }

            $moved = $rows->filter(fn ($t) => $t->isDirty())->each->save()->count();
            Audit::record('floor.layout_updated', $floor, null, ['tables_moved' => $moved], $branch->id);

            return DiningTable::query()->where('floor_id', $floor->id)->whereNull('archived_at')->with('floor:id,name')
                ->orderBy('sort_order')->orderBy('code')->get();
        });

        return ApiResponse::ok($tables, 'Layout saved');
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
