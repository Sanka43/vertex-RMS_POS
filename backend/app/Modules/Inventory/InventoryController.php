<?php

namespace App\Modules\Inventory;

use App\Core\Audit\Audit;
use App\Core\Authorization\Access;
use App\Core\Http\ApiResponse;
use App\Core\Http\RuleViolation;
use App\Modules\Business\Branch;
use App\Modules\Menu\MenuItem;
use App\Modules\Pos\Idempotency;
use Brick\Math\BigDecimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Basic inventory API (spec §6.9 limited by §17.1, docs/m7-spec.md). Items, units and categories are business-wide;
 * every call names a branch_id the caller holds the permission in, and the business comes from that branch.
 */
class InventoryController
{
    private const QTY = ['numeric', 'decimal:0,3', 'between:-99999999999,99999999999'];

    public function __construct(private Access $access, private InventoryService $inventory, private Idempotency $idempotency) {}

    private function branch(Request $request, string $code, ?string $id = null): Branch
    {
        $id ??= $request->validate(['branch_id' => ['required', 'uuid']])['branch_id'];
        $branch = Branch::query()->findOrFail($id);
        $this->access->authorizeBranch($request->user(), $code, $branch);

        return $branch;
    }

    public function units(Request $request): JsonResponse
    {
        $b = $this->branch($request, 'inventory.view');

        return ApiResponse::ok(UnitOfMeasure::query()->where('business_id', $b->business_id)->orderBy('name')->get(['id', 'name', 'abbreviation', 'unit_type']));
    }

    public function storeUnit(Request $request): JsonResponse
    {
        $b = $this->branch($request, 'inventory.manage');
        $data = $request->validate(['name' => ['required', 'string', 'max:40'], 'abbreviation' => ['required', 'string', 'max:10'],
            'unit_type' => ['required', Rule::in(['weight', 'volume', 'count'])]]);
        if (UnitOfMeasure::query()->where('business_id', $b->business_id)->whereRaw('lower(abbreviation) = lower(?)', [$data['abbreviation']])->exists()) {
            throw new RuleViolation('unit_taken', 'A unit with this abbreviation exists.', 409);
        }
        $unit = UnitOfMeasure::create($data + ['business_id' => $b->business_id]);
        Audit::created($unit, $b->id);

        return ApiResponse::ok($unit->only(['id', 'name', 'abbreviation', 'unit_type']), 'Unit created', 201);
    }

    public function categories(Request $request): JsonResponse
    {
        $b = $this->branch($request, 'inventory.view');

        return ApiResponse::ok(InventoryCategory::query()->where('business_id', $b->business_id)->orderBy('name')->get(['id', 'name', 'parent_id']));
    }

    public function storeCategory(Request $request): JsonResponse
    {
        $b = $this->branch($request, 'inventory.manage');
        $data = $request->validate(['name' => ['required', 'string', 'max:80'], 'parent_id' => ['nullable', 'uuid']]);
        if (($data['parent_id'] ?? null) && ! InventoryCategory::query()->where('business_id', $b->business_id)->whereKey($data['parent_id'])->exists()) {
            throw new RuleViolation('category_not_found', 'Parent category not found.', 422);
        }
        if (InventoryCategory::query()->where('business_id', $b->business_id)->whereRaw('lower(name) = lower(?)', [$data['name']])->exists()) {
            throw new RuleViolation('category_taken', 'A category with this name exists.', 409);
        }
        $cat = InventoryCategory::create($data + ['business_id' => $b->business_id]);
        Audit::created($cat, $b->id);

        return ApiResponse::ok($cat->only(['id', 'name', 'parent_id']), 'Category created', 201);
    }

    public function items(Request $request): JsonResponse
    {
        $b = $this->branch($request, 'inventory.view');
        $f = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'low' => ['nullable', 'boolean'], 'category_id' => ['nullable', 'uuid'],
            'status' => ['nullable', Rule::in(['active', 'inactive', 'all'])], 'item_type' => ['nullable', Rule::in(InventoryItem::TYPES)]]);
        $rows = $this->inventory->stockQuery($b, $this->locationId($request, $b))
            ->when($f['item_type'] ?? null, fn ($q, $v) => $q->where('i.item_type', $v))
            ->when($f['q'] ?? null, fn ($q, $s) => $q->where(fn ($w) => $w->where('i.name', 'ilike', '%'.addcslashes($s, '%_\\').'%')
                ->orWhere('i.item_code', 'ilike', '%'.addcslashes($s, '%_\\').'%')))
            ->when($f['category_id'] ?? null, fn ($q, $c) => $q->where('i.category_id', $c))
            ->when(($f['status'] ?? 'all') !== 'all', fn ($q) => $q->where('i.status', $f['status']))
            ->when($request->boolean('low'), fn ($q) => $q->whereRaw(InventoryService::LOW_SQL))
            ->orderBy('i.name')->limit(500)->get();

        return ApiResponse::ok($rows->map(fn ($r) => self::present($r))->all());
    }

    public function storeItem(Request $request): JsonResponse
    {
        $b = $this->branch($request, 'inventory.manage');
        $data = $this->itemData($request, $b, true);
        $item = InventoryService::db()->transaction(function () use ($data, $b) {
            $item = InventoryItem::create($data + ['business_id' => $b->business_id, 'status' => 'active']);
            Audit::created($item, $b->id);

            return $item;
        });

        return ApiResponse::ok(self::present($this->inventory->stockQuery($b)->where('i.id', $item->id)->first()), 'Stock item created', 201);
    }

    public function updateItem(Request $request, string $item): JsonResponse
    {
        $b = $this->branch($request, 'inventory.manage');
        $model = InventoryItem::query()->where('business_id', $b->business_id)->findOrFail($item);
        $data = $this->itemData($request, $b, false, $model->id);
        InventoryService::db()->transaction(fn () => Audit::saveWithTrail($model->fill($data), $b->id));

        return ApiResponse::ok(self::present($this->inventory->stockQuery($b)->where('i.id', $model->id)->first()), 'Stock item updated');
    }

    private function itemData(Request $request, Branch $b, bool $create, ?string $id = null): array
    {
        $req = $create ? 'required' : 'sometimes';
        $data = $request->validate([
            'item_code' => [$req, 'string', 'max:40'], 'name' => [$req, 'string', 'max:150'],
            'category_id' => ['nullable', 'uuid'], 'base_unit_id' => [$req, 'uuid'],
            'minimum_stock' => ['sometimes', 'numeric', 'decimal:0,3', 'min:0', 'max:99999999999'],
            'status' => $create ? ['prohibited'] : ['sometimes', Rule::in(['active', 'inactive'])],
            'item_type' => ['sometimes', Rule::in(InventoryItem::TYPES)],
            'standard_cost' => ['sometimes', 'nullable', 'numeric', 'decimal:0,4', 'min:0', 'max:9999999999'],
        ]);
        unset($data['branch_id']);
        if (isset($data['item_code']) && InventoryItem::query()->where('business_id', $b->business_id)->where('item_code', $data['item_code'])
            ->when($id, fn ($q) => $q->whereKeyNot($id))->exists()) {
            throw new RuleViolation('item_code_taken', 'Another stock item uses this code.', 409);
        }
        if (isset($data['base_unit_id']) && ! UnitOfMeasure::query()->where('business_id', $b->business_id)->whereKey($data['base_unit_id'])->exists()) {
            throw new RuleViolation('unit_not_found', 'Unit not found.', 422);
        }
        if (($data['category_id'] ?? null) && ! InventoryCategory::query()->where('business_id', $b->business_id)->whereKey($data['category_id'])->exists()) {
            throw new RuleViolation('category_not_found', 'Category not found.', 422);
        }

        return $data;
    }

    public function branchSettings(Request $request, string $item, string $branch): JsonResponse
    {
        $b = $this->branch($request, 'inventory.manage', $branch);
        $model = InventoryItem::query()->where('business_id', $b->business_id)->findOrFail($item);
        $data = $request->validate(['reorder_level' => ['required', 'numeric', 'decimal:0,3', 'min:0', 'max:99999999999'],
            'reorder_quantity' => ['nullable', 'numeric', 'decimal:0,3', 'gt:0', 'max:99999999999']]);
        InventoryService::db()->transaction(function () use ($model, $b, $data) {
            $old = InventoryItemBranchSetting::query()->where('inventory_item_id', $model->id)->where('branch_id', $b->id)->first();
            InventoryService::db()->table('inventory_item_branch_settings')->upsert([[
                'inventory_item_id' => $model->id, 'branch_id' => $b->id, 'business_id' => $b->business_id,
                'reorder_level' => (string) $data['reorder_level'], 'reorder_quantity' => isset($data['reorder_quantity']) ? (string) $data['reorder_quantity'] : null,
                'created_at' => now(), 'updated_at' => now(),
            ]], ['inventory_item_id', 'branch_id'], ['reorder_level', 'reorder_quantity', 'updated_at']);
            Audit::record('inventory.threshold_set', $model, $old?->only(['reorder_level', 'reorder_quantity']), $data, $b->id);
        });

        return ApiResponse::ok(self::present($this->inventory->stockQuery($b)->where('i.id', $model->id)->first()), 'Threshold saved');
    }

    public function links(Request $request, string $item): JsonResponse
    {
        $b = $this->branch($request, 'inventory.view');
        $menu = MenuItem::query()->where('business_id', $b->business_id)->findOrFail($item);

        return ApiResponse::ok($this->presentLinks($menu->id));
    }

    public function saveLinks(Request $request, string $item): JsonResponse
    {
        $b = $this->branch($request, 'inventory.manage');
        $menu = MenuItem::query()->where('business_id', $b->business_id)->findOrFail($item);
        $data = $request->validate(['links' => ['present', 'array', 'max:50'], 'links.*.inventory_item_id' => ['required', 'uuid', 'distinct'],
            'links.*.quantity_per_sale' => ['required', 'numeric', 'decimal:0,3', 'gt:0', 'max:99999999999']]);
        $ids = array_column($data['links'], 'inventory_item_id');
        if (InventoryItem::query()->where('business_id', $b->business_id)->whereIn('id', $ids)->count() !== count($ids)) {
            throw new RuleViolation('link_unit_invalid', 'Every link must name a stock item of this business.', 422);
        }
        InventoryService::db()->transaction(function () use ($menu, $data, $b) {
            $old = $this->presentLinks($menu->id);
            MenuItemStockLink::query()->where('menu_item_id', $menu->id)->delete();
            foreach ($data['links'] as $l) {
                MenuItemStockLink::create(['menu_item_id' => $menu->id, 'inventory_item_id' => $l['inventory_item_id'], 'business_id' => $b->business_id,
                    'quantity_per_sale' => (string) InventoryService::qty($l['quantity_per_sale'])]);
            }
            Audit::record('inventory.links_set', $menu, ['links' => $old], ['links' => $this->presentLinks($menu->id)], $b->id);
        });

        return ApiResponse::ok($this->presentLinks($menu->id), 'Stock usage saved');
    }

    private function presentLinks(string $menuItemId): array
    {
        return InventoryService::db()->table('menu_item_stock_links as k')->join('inventory_items as i', 'i.id', '=', 'k.inventory_item_id')
            ->leftJoin('units_of_measure as u', 'u.id', '=', 'i.base_unit_id')->where('k.menu_item_id', $menuItemId)->orderBy('i.name')
            ->get(['k.inventory_item_id', 'i.name', 'i.item_code', 'i.status', 'u.abbreviation as unit', 'k.quantity_per_sale'])
            ->map(fn ($r) => (array) $r)->all();
    }

    public function adjust(Request $request, string $branch): JsonResponse
    {
        return $this->post($request, $branch, 'adjustment');
    }

    public function opening(Request $request, string $branch): JsonResponse
    {
        return $this->post($request, $branch, 'opening');
    }

    private function post(Request $request, string $branch, string $type): JsonResponse
    {
        $b = $this->branch($request, 'inventory.adjust', $branch);
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:255'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.inventory_item_id' => ['required', 'uuid', 'distinct'],
            'items.*.quantity_after' => ['required_without:items.*.delta', 'prohibits:items.*.delta', 'nullable', ...self::QTY],
            'items.*.delta' => ['required_without:items.*.quantity_after', 'nullable', ...self::QTY],
        ]);

        return $this->idempotency->run($request, "stock.$type:".$b->id, function () use ($request, $b, $type, $data) {
            $adj = $this->inventory->adjust($b, $type, $data['reason'], $data['items'], $request->user()->id, $this->locationId($request, $b));

            return ApiResponse::ok([
                'id' => $adj->id, 'adjustment_number' => $adj->adjustment_number, 'adjustment_type' => $adj->adjustment_type, 'reason' => $adj->reason,
                'items' => StockAdjustmentItem::query()->where('adjustment_id', $adj->id)->get(['inventory_item_id', 'quantity_before', 'quantity_after']),
            ], $type === 'opening' ? 'Opening stock posted' : 'Adjustment posted', 201);
        });
    }

    public function movements(Request $request, string $branch): JsonResponse
    {
        $b = $this->branch($request, 'inventory.view', $branch);
        $f = $request->validate(['item_id' => ['nullable', 'uuid'], 'type' => ['nullable', Rule::in(StockMovement::TYPES)],
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'per_page' => ['nullable', 'integer', 'between:1,200']]);
        $page = StockMovement::query()->where('branch_id', $b->id)
            ->when($request->filled('location_id'), fn ($q) => $q->where('location_id', $this->locationId($request, $b)))
            ->when($f['item_id'] ?? null, fn ($q, $v) => $q->where('inventory_item_id', $v))
            ->when($f['type'] ?? null, fn ($q, $v) => $q->where('movement_type', $v))
            ->when($f['from'] ?? null, fn ($q, $v) => $q->where('created_at', '>=', $v))
            ->when($f['to'] ?? null, fn ($q, $v) => $q->where('created_at', '<=', $v))
            ->orderByDesc('created_at')->orderByDesc('id')->paginate($f['per_page'] ?? 50);

        return ApiResponse::ok(collect($page->items())->map(fn (StockMovement $m) => [
            'id' => $m->id, 'inventory_item_id' => $m->inventory_item_id, 'location_id' => $m->location_id, 'movement_type' => $m->movement_type, 'quantity' => $m->quantity,
            'reference_type' => $m->reference_type, 'reference_id' => $m->reference_id, 'reason' => $m->reason,
            'created_by' => $m->created_by, 'created_at' => $m->created_at?->toIso8601String(),
        ])->all(), 'OK', 200, ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]);
    }

    public function low(Request $request, string $branch): JsonResponse
    {
        $b = $this->branch($request, 'inventory.view', $branch);

        return ApiResponse::ok($this->inventory->stockQuery($b, $this->locationId($request, $b))->whereRaw(InventoryService::LOW_SQL)->orderBy('i.name')->get()->map(fn ($r) => self::present($r))->all());
    }

    public function summary(Request $request, string $branch): JsonResponse
    {
        $b = $this->branch($request, 'inventory.view', $branch);
        $loc = $this->locationId($request, $b);
        $q = $this->inventory->stockQuery($b, $loc);

        return ApiResponse::ok([
            'branch_id' => $b->id, 'location_id' => $loc,
            'item_count' => (clone $q)->where('i.status', 'active')->count(),
            'low_stock_count' => (clone $q)->whereRaw(InventoryService::LOW_SQL)->count(),
        ]);
    }

    public static function present($r): array
    {
        return [
            'id' => $r->id, 'item_code' => $r->item_code, 'name' => $r->name, 'category_id' => $r->category_id, 'base_unit_id' => $r->base_unit_id,
            'unit' => $r->unit, 'status' => $r->status, 'minimum_stock' => (string) InventoryService::qty($r->minimum_stock),
            'on_hand' => (string) InventoryService::qty($r->on_hand),
            'avg_unit_cost' => isset($r->avg_unit_cost) ? (string) BigDecimal::of((string) $r->avg_unit_cost)->toScale(4) : null, 'reorder_level' => (string) InventoryService::qty($r->reorder_level),
            'reorder_quantity' => $r->reorder_quantity === null ? null : (string) InventoryService::qty($r->reorder_quantity), 'is_low' => (bool) $r->is_low,
            'item_type' => $r->item_type, 'standard_cost' => $r->standard_cost === null ? null : (string) BigDecimal::of((string) $r->standard_cost)->toScale(4),
        ];
    }

    /** Optional location_id (M11a): an active store of this branch; the default store when absent. */
    public function locationId(Request $request, Branch $b): string
    {
        $id = $request->validate(['location_id' => ['nullable', 'uuid']])['location_id'] ?? null;

        return InventoryService::location($b, $id);
    }
}
