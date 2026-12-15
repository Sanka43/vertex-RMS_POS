<?php

namespace App\Modules\Kitchen;

use App\Core\Audit\Audit;
use App\Core\Authorization\Access;
use App\Core\Http\ApiResponse;
use App\Core\Http\RuleViolation;
use App\Modules\Business\Branch;
use App\Modules\Menu\MenuScope;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Stations and item routing (docs/m5-spec.md §5.1). No delete: archive / restore. */
class StationController
{
    public function __construct(private Access $access, private KitchenService $kitchen, private KitchenPresenter $present) {}

    /** Not paginated: a branch has few stations. */
    public function index(Request $request, Branch $branch): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'kds.view', $branch);
        $this->kitchen->defaultStation($branch);
        $all = $request->boolean('include_archived') && $this->access->allows($request->user(), 'kds.stations.manage', $branch->business_id, $branch->id);

        $stations = $this->query($branch)->unless($all, fn ($q) => $q->whereNull('archived_at'))
            ->orderByDesc('is_default')->orderBy('sort_order')->orderBy('name')->get();

        return ApiResponse::ok($stations->map(fn ($s) => $this->present->station($s))->all(), meta: ['total' => $stations->count()]);
    }

    public function store(Request $request, Branch $branch): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'kds.stations.manage', $branch);
        $data = $this->validated($request, $branch, null);

        $station = $this->guarded(fn () => DB::connection('tenant')->transaction(function () use ($branch, $data) {
            $makeDefault = $data['is_default'] ?? false;
            if ($makeDefault) {
                $this->clearDefault($branch);
            }
            $station = KitchenStation::create(['business_id' => $branch->business_id, 'branch_id' => $branch->id,
                'name' => $data['name'], 'station_code' => $data['station_code'], 'is_default' => $makeDefault, 'sort_order' => $data['sort_order'] ?? 0]);
            Audit::created($station, $branch->id);
            $this->changed($branch, $station);

            return $station;
        }));

        return ApiResponse::ok($this->show($branch, $station->id), 'Station created', 201);
    }

    public function update(Request $request, Branch $branch, string $station): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'kds.stations.manage', $branch);
        $model = $this->find($branch, $station);
        $data = $this->validated($request, $branch, $model);

        $this->guarded(fn () => DB::connection('tenant')->transaction(function () use ($branch, $station, $data) {
            $model = $this->find($branch, $station, lock: true);
            if (array_key_exists('is_default', $data) && $data['is_default'] !== $model->is_default) {
                if (! $data['is_default']) {
                    throw new RuleViolation('default_station_required', 'Make another station the default instead.');
                }
                if ($model->archived_at !== null) {
                    throw new RuleViolation('station_archived', 'Restore this station before making it the default.');
                }
                // D19: the partial unique index allows one default, so clear the old one first.
                $this->clearDefault($branch);
            }
            $model->fill($data);
            Audit::saveWithTrail($model, $branch->id);
            $this->changed($branch, $model);
        }));

        return ApiResponse::ok($this->show($branch, $station), 'Station updated');
    }

    public function archive(Request $request, Branch $branch, string $station): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'kds.stations.manage', $branch);

        DB::connection('tenant')->transaction(function () use ($branch, $station) {
            $model = $this->find($branch, $station, lock: true);
            if ($model->is_default) {
                throw new RuleViolation('default_station_required', 'The default station cannot be archived.');
            }
            $model->archived_at ??= now();
            Audit::saveWithTrail($model, $branch->id);
            $this->changed($branch, $model);
        });

        return ApiResponse::ok($this->show($branch, $station), 'Station archived');
    }

    public function restore(Request $request, Branch $branch, string $station): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'kds.stations.manage', $branch);

        DB::connection('tenant')->transaction(function () use ($branch, $station) {
            $model = $this->find($branch, $station, lock: true);
            if ($model->archived_at !== null && KitchenStation::query()->where('branch_id', $branch->id)->whereNull('archived_at')
                ->whereRaw('lower(name) = lower(?)', [$model->name])->exists()) {
                throw ValidationException::withMessages(['name' => 'Another station already uses this name.']);
            }
            $model->archived_at = null;
            Audit::saveWithTrail($model, $branch->id);
            $this->changed($branch, $model);
        });

        return ApiResponse::ok($this->show($branch, $station), 'Station restored');
    }

    public function routes(Request $request, Branch $branch): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'kds.view', $branch);
        $default = $this->kitchen->defaultStation($branch);
        $routes = DB::connection('tenant')->table('kitchen_station_menu_items as r')
            ->join('menu_items as i', 'i.id', '=', 'r.menu_item_id')->join('kitchen_stations as s', 's.id', '=', 'r.station_id')
            ->where('r.branch_id', $branch->id)->orderBy('i.name')
            ->get(['r.menu_item_id', 'i.name as item_name', 'r.station_id', 's.name as station_name']);

        return ApiResponse::ok(['default_station_id' => $default->id, 'routes' => $routes->map(fn ($r) => (array) $r)->all()]);
    }

    /** Replaces this station's routed items; items routed elsewhere move here. */
    public function items(Request $request, Branch $branch, string $station): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'kds.stations.manage', $branch);
        $this->find($branch, $station);
        $data = $request->validate([
            'menu_item_ids' => ['present', 'array', 'max:500'],
            'menu_item_ids.*' => ['uuid', 'distinct', Rule::exists('tenant.menu_items', 'id')
                ->where('business_id', $branch->business_id)->whereNull('archived_at')],
        ]);
        $ids = array_values($data['menu_item_ids']);

        DB::connection('tenant')->transaction(function () use ($branch, $station, $ids) {
            $model = $this->find($branch, $station, lock: true);
            if ($model->archived_at !== null) {
                throw new RuleViolation('station_archived', 'Restore this station before routing items to it.');
            }
            $table = DB::connection('tenant')->table('kitchen_station_menu_items');
            $old = (clone $table)->where('branch_id', $branch->id)->where('station_id', $model->id)->orderBy('menu_item_id')->pluck('menu_item_id')->all();
            $moved = (clone $table)->where('branch_id', $branch->id)->whereIn('menu_item_id', $ids)->where('station_id', '!=', $model->id)
                ->distinct()->pluck('station_id');

            (clone $table)->where('branch_id', $branch->id)->where('station_id', $model->id)->whereNotIn('menu_item_id', $ids)->delete();
            if ($ids) {
                (clone $table)->upsert(array_map(fn ($id) => ['business_id' => $branch->business_id, 'branch_id' => $branch->id,
                    'station_id' => $model->id, 'menu_item_id' => $id, 'created_at' => now()], $ids), ['branch_id', 'menu_item_id'], ['station_id']);
            }
            sort($ids);
            Audit::record('routing_changed', $model, ['menu_item_ids' => $old], ['menu_item_ids' => $ids], $branch->id);
            $this->changed($branch, $model);
            foreach ($moved as $other) {
                $this->kitchen->broadcast($branch, 'kitchen.station.updated', fn () => ['station_id' => $other]);
            }
        });

        return ApiResponse::ok(['station_id' => $station, 'menu_item_ids' => $ids], 'Routing saved');
    }

    /** Two concurrent writes can still race the unique indexes (default, name, code): 409, never a 500. */
    private function guarded(\Closure $write): mixed
    {
        try {
            return $write();
        } catch (UniqueConstraintViolationException) {
            throw new RuleViolation('station_conflict', 'Another change to the stations just happened. Reload and try again.', 409);
        }
    }

    private function query(Branch $branch)
    {
        return KitchenStation::query()->where('branch_id', $branch->id)->select('kitchen_stations.*')
            ->selectSub(fn ($q) => $q->from('kitchen_station_menu_items')->selectRaw('count(*)')->whereColumn('station_id', 'kitchen_stations.id'), 'item_count')
            ->selectSub(fn ($q) => $q->from('kitchen_tickets')->selectRaw('count(*)')->whereColumn('station_id', 'kitchen_stations.id')
                ->whereIn('status', KitchenTicket::ACTIVE), 'active_ticket_count');
    }

    private function show(Branch $branch, string $id): array
    {
        return $this->present->station($this->query($branch)->findOrFail($id));
    }

    private function find(Branch $branch, string $id, bool $lock = false): KitchenStation
    {
        return KitchenStation::query()->where('branch_id', $branch->id)->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($id);
    }

    private function clearDefault(Branch $branch): void
    {
        foreach (KitchenStation::query()->where('branch_id', $branch->id)->where('is_default', true)->lockForUpdate()->get() as $old) {
            $old->is_default = false;
            Audit::saveWithTrail($old, $branch->id);
        }
    }

    private function changed(Branch $branch, KitchenStation $station): void
    {
        $this->kitchen->broadcast($branch, 'kitchen.station.updated', fn () => ['station_id' => $station->id]);
    }

    private function validated(Request $request, Branch $branch, ?KitchenStation $station): array
    {
        if (is_string($request->input('station_code'))) {
            $request->merge(['station_code' => strtoupper(trim($request->input('station_code')))]);
        }
        $required = $station ? 'sometimes' : 'required';

        return $request->validate([
            'name' => [$required, 'string', 'max:60', MenuScope::uniqueCi('kitchen_stations', 'name', ['branch_id' => $branch->id], $station?->id, activeOnly: true)],
            'station_code' => [$required, 'string', 'max:20', 'regex:/^[A-Z0-9_-]+$/',
                Rule::unique('tenant.kitchen_stations', 'station_code')->where('branch_id', $branch->id)->ignore($station?->id)],
            'is_default' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'between:0,9999'],
        ]);
    }
}
