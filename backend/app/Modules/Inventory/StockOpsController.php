<?php

namespace App\Modules\Inventory;

use App\Core\Audit\Audit;
use App\Core\Authorization\Access;
use App\Core\Http\ApiResponse;
use App\Core\Http\RuleViolation;
use App\Modules\Business\Branch;
use App\Modules\Pos\Idempotency;
use Brick\Math\BigDecimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * M11a inventory foundation API (docs/m11-spec.md §a): stores, item units, wastage, stock counts, reorder suggestions.
 * Branch scope is checked like M7 (Access::authorizeBranch on the {branch} or branch_id).
 */
class StockOpsController
{
    private const QTY = ['numeric', 'decimal:0,3', 'min:0', 'max:99999999999'];

    public function __construct(private Access $access, private InventoryService $inventory, private StockCountService $counts, private Idempotency $idempotency) {}

    private function branch(Request $request, string $code, ?string $id = null): Branch
    {
        $id ??= $request->validate(['branch_id' => ['required', 'uuid']])['branch_id'];
        $branch = Branch::query()->findOrFail($id);
        $this->access->authorizeBranch($request->user(), $code, $branch);

        return $branch;
    }

    // ---- Stores ----

    public function locations(Request $request, string $branch): JsonResponse
    {
        $b = $this->branch($request, 'inventory.view', $branch);
        InventoryService::defaultLocationId($b->business_id, $b->id);

        return ApiResponse::ok(InventoryLocation::query()->where('branch_id', $b->id)->orderByDesc('is_default')->orderBy('name')->get()
            ->map(fn ($l) => self::presentLocation($l))->all());
    }

    public function storeLocation(Request $request, string $branch): JsonResponse
    {
        $b = $this->branch($request, 'inventory.manage', $branch);
        $data = $request->validate(['name' => ['required', 'string', 'min:2', 'max:80']]);
        $this->uniqueName($b, $data['name']);
        InventoryService::defaultLocationId($b->business_id, $b->id);
        $loc = InventoryService::db()->transaction(function () use ($b, $data) {
            $loc = InventoryLocation::create(['business_id' => $b->business_id, 'branch_id' => $b->id, 'name' => trim($data['name']), 'is_default' => false, 'status' => 'active']);
            Audit::created($loc, $b->id);

            return $loc;
        });

        return ApiResponse::ok(self::presentLocation($loc), 'Store created', 201);
    }

    public function updateLocation(Request $request, string $branch, string $location): JsonResponse
    {
        $b = $this->branch($request, 'inventory.manage', $branch);
        $loc = InventoryLocation::query()->where('branch_id', $b->id)->findOrFail($location);
        $data = $request->validate(['name' => ['sometimes', 'string', 'min:2', 'max:80'], 'status' => ['sometimes', Rule::in(['active', 'inactive'])],
            'is_default' => ['sometimes', 'accepted']]);
        if (isset($data['name'])) {
            $this->uniqueName($b, $data['name'], $loc->id);
            $data['name'] = trim($data['name']);
        }
        InventoryService::db()->transaction(function () use ($b, $loc, $data) {
            $loc = InventoryLocation::query()->lockForUpdate()->findOrFail($loc->id);
            if (($data['status'] ?? null) === 'inactive' && $loc->status === 'active') {
                if ($loc->is_default) {
                    throw new RuleViolation('location_is_default', 'Make another store the default first.', 409);
                }
                if (InventoryService::db()->table('stock_balances')->where('location_id', $loc->id)->where('quantity_on_hand', '<>', 0)->exists()) {
                    throw new RuleViolation('location_has_stock', 'Move or adjust this store\'s stock to zero before deactivating it.', 409);
                }
            }
            $makeDefault = ! empty($data['is_default']) && ! $loc->is_default;
            unset($data['is_default']);
            if ($makeDefault) {
                if (($data['status'] ?? $loc->status) !== 'active') {
                    throw new RuleViolation('location_inactive', 'An inactive store cannot be the default.', 409);
                }
                $old = InventoryLocation::query()->where('branch_id', $b->id)->where('is_default', true)->lockForUpdate()->first();
                $old?->update(['is_default' => false]);
            }
            Audit::saveWithTrail($loc->fill($data + ($makeDefault ? ['is_default' => true] : [])), $b->id);
        });

        return ApiResponse::ok(self::presentLocation($loc->fresh()), 'Store updated');
    }

    private function uniqueName(Branch $b, string $name, ?string $except = null): void
    {
        if (InventoryLocation::query()->where('branch_id', $b->id)->whereRaw('lower(name) = lower(?)', [trim($name)])->when($except, fn ($q) => $q->whereKeyNot($except))->exists()) {
            throw new RuleViolation('location_name_taken', 'Another store in this branch has this name.', 409);
        }
    }

    public static function presentLocation(InventoryLocation $l): array
    {
        return ['id' => $l->id, 'branch_id' => $l->branch_id, 'name' => $l->name, 'is_default' => $l->is_default, 'status' => $l->status];
    }

    // ---- Item units ----

    public function units(Request $request, string $item): JsonResponse
    {
        $b = $this->branch($request, 'inventory.view');
        $model = InventoryItem::query()->where('business_id', $b->business_id)->findOrFail($item);

        return ApiResponse::ok($this->presentUnits($model));
    }

    public function saveUnits(Request $request, string $item): JsonResponse
    {
        $b = $this->branch($request, 'inventory.manage');
        $model = InventoryItem::query()->where('business_id', $b->business_id)->findOrFail($item);
        $data = $request->validate(['units' => ['present', 'array', 'max:20'], 'units.*.unit_id' => ['required', 'uuid', 'distinct'],
            'units.*.factor_to_base' => ['required', 'numeric', 'decimal:0,6', 'gt:0', 'max:999999999']]);
        $ids = array_column($data['units'], 'unit_id');
        if (in_array($model->base_unit_id, $ids, true)) {
            throw new RuleViolation('unit_not_allowed', 'The base unit is always 1; leave it out.', 422);
        }
        if (UnitOfMeasure::query()->where('business_id', $b->business_id)->whereIn('id', $ids)->count() !== count($ids)) {
            throw new RuleViolation('unit_not_found', 'Unit not found.', 422);
        }
        InventoryService::db()->transaction(function () use ($model, $data, $b) {
            $old = $this->presentUnits($model);
            InventoryItemUnit::query()->where('inventory_item_id', $model->id)->delete();
            foreach ($data['units'] as $u) {
                InventoryItemUnit::create(['inventory_item_id' => $model->id, 'unit_id' => $u['unit_id'], 'business_id' => $b->business_id,
                    'factor_to_base' => (string) BigDecimal::of((string) $u['factor_to_base'])->toScale(6)]);
            }
            Audit::record('inventory.units_set', $model, ['units' => $old['units']], ['units' => $this->presentUnits($model)['units']], $b->id);
        });

        return ApiResponse::ok($this->presentUnits($model), 'Units saved');
    }

    /** Base unit, the item's own units, and business conversions into the base unit: every unit an entry may use. */
    private function presentUnits(InventoryItem $item): array
    {
        $db = InventoryService::db();
        $own = $db->table('inventory_item_units as x')->join('units_of_measure as u', 'u.id', '=', 'x.unit_id')->where('x.inventory_item_id', $item->id)
            ->orderBy('u.name')->get(['x.unit_id', 'u.abbreviation', 'u.name', 'x.factor_to_base'])
            ->map(fn ($r) => ['unit_id' => $r->unit_id, 'abbreviation' => $r->abbreviation, 'name' => $r->name, 'factor_to_base' => (string) BigDecimal::of($r->factor_to_base)->toScale(6)]);
        $global = $db->table('unit_conversions as c')->join('units_of_measure as u', 'u.id', '=', 'c.from_unit_id')->where('c.to_unit_id', $item->base_unit_id)
            ->whereNotIn('c.from_unit_id', $own->pluck('unit_id'))->get(['c.from_unit_id', 'u.abbreviation', 'u.name', 'c.factor'])
            ->map(fn ($r) => ['unit_id' => $r->from_unit_id, 'abbreviation' => $r->abbreviation, 'name' => $r->name, 'factor_to_base' => (string) BigDecimal::of($r->factor)->toScale(6)]);
        $base = UnitOfMeasure::query()->find($item->base_unit_id);

        return ['inventory_item_id' => $item->id, 'base_unit' => ['unit_id' => $base->id, 'abbreviation' => $base->abbreviation, 'name' => $base->name],
            'units' => $own->values()->all(), 'conversions' => $global->values()->all()];
    }

    // ---- Wastage ----

    /**
     * What the wastage form needs, for holders of inventory.wastage only (Kitchen has no inventory.view):
     * active stores and active items, each with every unit an entry may use (base first, factor to base).
     */
    public function wastageOptions(Request $request, string $branch): JsonResponse
    {
        $b = $this->branch($request, 'inventory.wastage', $branch);
        $db = InventoryService::db();
        $items = $db->table('inventory_items as i')->join('units_of_measure as u', 'u.id', '=', 'i.base_unit_id')
            ->where('i.business_id', $b->business_id)->where('i.status', 'active')->orderBy('i.name')
            ->get(['i.id', 'i.name', 'i.item_code', 'i.base_unit_id', 'u.abbreviation']);
        $own = $db->table('inventory_item_units as x')->join('units_of_measure as u', 'u.id', '=', 'x.unit_id')
            ->whereIn('x.inventory_item_id', $items->pluck('id'))->orderBy('u.name')->get(['x.inventory_item_id', 'x.unit_id', 'u.abbreviation', 'x.factor_to_base'])
            ->groupBy('inventory_item_id');
        $conv = $db->table('unit_conversions as c')->join('units_of_measure as u', 'u.id', '=', 'c.from_unit_id')
            ->get(['c.to_unit_id', 'c.from_unit_id', 'u.abbreviation', 'c.factor'])->groupBy('to_unit_id');
        $f = fn ($v) => (string) BigDecimal::of((string) $v)->toScale(6);

        return ApiResponse::ok([
            'locations' => InventoryLocation::query()->where('branch_id', $b->id)->where('status', 'active')->orderByDesc('is_default')->orderBy('name')->get()
                ->map(fn ($l) => self::presentLocation($l))->all(),
            'items' => $items->map(function ($i) use ($own, $conv, $f) {
                $units = collect([['unit_id' => $i->base_unit_id, 'abbreviation' => $i->abbreviation, 'factor_to_base' => $f(1)]]);
                foreach ($own[$i->id] ?? [] as $u) {
                    $units->push(['unit_id' => $u->unit_id, 'abbreviation' => $u->abbreviation, 'factor_to_base' => $f($u->factor_to_base)]);
                }
                foreach ($conv[$i->base_unit_id] ?? [] as $c) {
                    if (! $units->contains('unit_id', $c->from_unit_id)) {
                        $units->push(['unit_id' => $c->from_unit_id, 'abbreviation' => $c->abbreviation, 'factor_to_base' => $f($c->factor)]);
                    }
                }

                return ['id' => $i->id, 'name' => $i->name, 'item_code' => $i->item_code, 'units' => $units->values()->all()];
            })->all(),
        ]);
    }

    public function wastage(Request $request, string $branch): JsonResponse
    {
        $b = $this->branch($request, 'inventory.wastage', $branch);
        $data = $request->validate([
            'location_id' => ['nullable', 'uuid'],
            'reason' => ['required', Rule::in(WastageRecord::REASONS)], 'note' => ['nullable', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1', 'max:100'], 'items.*.inventory_item_id' => ['required', 'uuid', 'distinct'],
            'items.*.quantity' => ['required', ...self::QTY, 'gt:0'], 'items.*.unit_id' => ['nullable', 'uuid'],
        ]);

        return $this->idempotency->run($request, 'stock.wastage:'.$b->id, function () use ($request, $b, $data) {
            $loc = InventoryService::location($b, $data['location_id'] ?? null);
            $rec = InventoryService::db()->transaction(fn () => $this->inventory->wastage($b, $loc, $data['reason'], $data['note'] ?? null, $data['items'], $request->user()->id));

            return ApiResponse::ok($this->presentWastage($rec), 'Wastage recorded', 201);
        });
    }

    public function wastageList(Request $request, string $branch): JsonResponse
    {
        $b = $this->branch($request, 'inventory.wastage', $branch);
        $f = $request->validate(['location_id' => ['nullable', 'uuid'], 'reason' => ['nullable', Rule::in(WastageRecord::REASONS)],
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'per_page' => ['nullable', 'integer', 'between:1,200']]);
        $page = WastageRecord::query()->where('branch_id', $b->id)
            ->when($f['location_id'] ?? null, fn ($q, $v) => $q->where('location_id', $v))
            ->when($f['reason'] ?? null, fn ($q, $v) => $q->where('reason', $v))
            ->when($f['from'] ?? null, fn ($q, $v) => $q->where('created_at', '>=', $v))
            ->when($f['to'] ?? null, fn ($q, $v) => $q->where('created_at', '<=', $v))
            ->orderByDesc('created_at')->orderByDesc('id')->paginate($f['per_page'] ?? 50);

        return ApiResponse::ok(collect($page->items())->map(fn ($r) => $this->presentWastage($r))->all(), 'OK', 200,
            ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]);
    }

    private function presentWastage(WastageRecord $r): array
    {
        return ['id' => $r->id, 'wastage_number' => $r->wastage_number, 'location_id' => $r->location_id, 'reason' => $r->reason, 'note' => $r->note,
            'created_by' => $r->created_by, 'created_at' => $r->created_at?->toIso8601String(),
            'items' => InventoryService::db()->table('wastage_items as w')->join('inventory_items as i', 'i.id', '=', 'w.inventory_item_id')
                ->join('units_of_measure as u', 'u.id', '=', 'w.unit_id')->where('w.wastage_id', $r->id)->orderBy('i.name')
                ->get(['w.inventory_item_id', 'i.name', 'w.quantity', 'w.unit_id', 'u.abbreviation as unit', 'w.base_quantity'])->map(fn ($x) => (array) $x)->all()];
    }

    // ---- Stock counts ----

    public function countList(Request $request, string $branch): JsonResponse
    {
        $b = $this->branch($request, 'inventory.adjust', $branch);
        $f = $request->validate(['status' => ['nullable', Rule::in(['draft', 'submitted', 'posted', 'cancelled'])], 'per_page' => ['nullable', 'integer', 'between:1,200']]);
        $page = StockCount::query()->where('branch_id', $b->id)->when($f['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->orderByDesc('created_at')->orderByDesc('id')->paginate($f['per_page'] ?? 50);

        return ApiResponse::ok(collect($page->items())->map(fn ($c) => $this->presentCount($c, false))->all(), 'OK', 200,
            ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]);
    }

    public function countShow(Request $request, string $branch, string $count): JsonResponse
    {
        $b = $this->branch($request, 'inventory.adjust', $branch);

        return ApiResponse::ok($this->presentCount(StockCount::query()->where('branch_id', $b->id)->findOrFail($count)));
    }

    public function countStart(Request $request, string $branch): JsonResponse
    {
        $b = $this->branch($request, 'inventory.adjust', $branch);
        $data = $request->validate(['location_id' => ['nullable', 'uuid'], 'item_ids' => ['nullable', 'array', 'max:2000'], 'item_ids.*' => ['uuid'],
            'category_id' => ['nullable', 'uuid'], 'note' => ['nullable', 'string', 'max:255']]);
        $loc = InventoryService::location($b, $data['location_id'] ?? null);
        $c = InventoryService::db()->transaction(fn () => $this->counts->start($b, $loc, $data['item_ids'] ?? null, $data['category_id'] ?? null, $data['note'] ?? null, $request->user()->id));

        return ApiResponse::ok($this->presentCount($c), 'Count started', 201);
    }

    public function countLines(Request $request, string $branch, string $count): JsonResponse
    {
        $b = $this->branch($request, 'inventory.adjust', $branch);
        $c = StockCount::query()->where('branch_id', $b->id)->findOrFail($count);
        $data = $request->validate(['lines' => ['required', 'array', 'min:1', 'max:2000'], 'lines.*.inventory_item_id' => ['required', 'uuid', 'distinct'],
            'lines.*.counted_quantity' => ['present', 'nullable', ...self::QTY], 'lines.*.unit_id' => ['nullable', 'uuid']]);
        InventoryService::db()->transaction(fn () => $this->counts->saveLines(StockCount::query()->lockForUpdate()->findOrFail($c->id), $data['lines']));

        return ApiResponse::ok($this->presentCount($c->fresh()), 'Count saved');
    }

    public function countSubmit(Request $request, string $branch, string $count): JsonResponse
    {
        return $this->countStep($request, $branch, $count, fn ($c) => $this->counts->submit($c), 'Count submitted');
    }

    public function countPost(Request $request, string $branch, string $count): JsonResponse
    {
        return $this->countStep($request, $branch, $count, fn ($c, $b) => $this->counts->post($c, $b, $request->user()), 'Count posted');
    }

    public function countCancel(Request $request, string $branch, string $count): JsonResponse
    {
        return $this->countStep($request, $branch, $count, fn ($c) => $this->counts->cancel($c), 'Count cancelled');
    }

    private function countStep(Request $request, string $branch, string $count, callable $step, string $message): JsonResponse
    {
        $b = $this->branch($request, 'inventory.adjust', $branch);
        $c = StockCount::query()->where('branch_id', $b->id)->findOrFail($count);
        InventoryService::db()->transaction(fn () => $step(StockCount::query()->lockForUpdate()->findOrFail($c->id), $b));

        return ApiResponse::ok($this->presentCount($c->fresh()), $message);
    }

    private function presentCount(StockCount $c, bool $lines = true): array
    {
        $out = ['id' => $c->id, 'count_number' => $c->count_number, 'location_id' => $c->location_id, 'status' => $c->status, 'note' => $c->note,
            'counted_by' => $c->counted_by, 'posted_by' => $c->posted_by, 'variance_value' => $c->variance_value === null ? null : (string) $c->variance_value,
            'created_at' => $c->created_at?->toIso8601String(), 'submitted_at' => $c->submitted_at?->toIso8601String(), 'posted_at' => $c->posted_at?->toIso8601String()];
        if ($lines) {
            $out['lines'] = InventoryService::db()->table('stock_count_lines as l')->join('inventory_items as i', 'i.id', '=', 'l.inventory_item_id')
                ->join('units_of_measure as u', 'u.id', '=', 'i.base_unit_id')->where('l.count_id', $c->id)->orderBy('i.name')
                ->get(['l.inventory_item_id', 'i.name', 'i.item_code', 'u.abbreviation as base_unit', 'l.system_qty', 'l.counted_quantity', 'l.unit_id', 'l.counted_qty', 'l.variance'])
                ->map(fn ($r) => (array) $r)->all();
        }

        return $out;
    }

    // ---- Reorder suggestions ----

    /** Items at/below reorder level; suggested = reorder_quantity, else reorder_level × 2 − on_hand (base unit, never below 0). */
    public function reorder(Request $request, string $branch, InventoryController $items): JsonResponse
    {
        $b = $this->branch($request, 'inventory.view', $branch);
        $rows = $this->inventory->stockQuery($b, $items->locationId($request, $b))->whereRaw(InventoryService::LOW_SQL)->orderBy('i.name')->get();

        return ApiResponse::ok($rows->map(function ($r) {
            $onHand = InventoryService::qty($r->on_hand);
            $suggested = $r->reorder_quantity !== null ? InventoryService::qty($r->reorder_quantity)
                : InventoryService::qty($r->reorder_level)->multipliedBy(2)->minus($onHand);

            return InventoryController::present($r) + ['suggested_quantity' => (string) BigDecimal::max($suggested, BigDecimal::zero())->toScale(3)];
        })->all());
    }
}
