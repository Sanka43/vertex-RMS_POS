<?php

namespace App\Modules\Inventory;

use App\Core\Authorization\Access;
use App\Core\Http\ApiResponse;
use App\Core\Http\RuleViolation;
use App\Modules\Business\Branch;
use App\Modules\Menu\MenuItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Recipes and food cost API (docs/m11-spec.md §b). Recipes are business-wide: every call names a branch_id the caller holds
 * the permission in (as M7 items); cost and margin use that branch's prices.
 */
class RecipeController
{
    public function __construct(private Access $access, private RecipeService $recipes) {}

    private function branch(Request $request, string $code, ?string $id = null): Branch
    {
        $id ??= $request->validate(['branch_id' => ['required', 'uuid']])['branch_id'];
        $branch = Branch::query()->findOrFail($id);
        $this->access->authorizeBranch($request->user(), $code, $branch);

        return $branch;
    }

    private function rules(bool $create): array
    {
        return [
            'yield_quantity' => ['sometimes', 'numeric', 'decimal:0,3', 'gt:0', 'max:999999999'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'lines' => [$create ? 'present' : 'sometimes', 'array', 'max:100'],
            'lines.*.inventory_item_id' => ['nullable', 'uuid', 'required_without:lines.*.sub_family_id', 'prohibits:lines.*.sub_family_id'],
            'lines.*.sub_family_id' => ['nullable', 'uuid'],
            'lines.*.quantity' => ['required', 'numeric', 'decimal:0,3', 'gt:0', 'max:999999999'],
            'lines.*.unit_id' => ['nullable', 'uuid'],
            'lines.*.loss_percent' => ['sometimes', 'numeric', 'decimal:0,2', 'min:0', 'lt:100'],
            'lines.*.note' => ['sometimes', 'nullable', 'string', 'max:120'],
        ];
    }

    private function find(Branch $b, string $id): object
    {
        return InventoryService::db()->table('recipes')->where('business_id', $b->business_id)->where('id', $id)->first()
            ?? throw new RuleViolation('recipe_not_found', 'Recipe not found.', 404);
    }

    public function forMenuItem(Request $request, string $item): JsonResponse
    {
        $b = $this->branch($request, 'inventory.view');
        $menu = MenuItem::query()->where('business_id', $b->business_id)->findOrFail($item);
        $rows = InventoryService::db()->table('recipes')->where('menu_item_id', $menu->id)->orderBy('item_variant_id')->orderByDesc('version')->get();

        return ApiResponse::ok($rows->map(fn ($r) => $this->present($r))->all());
    }

    public function storeForMenuItem(Request $request, string $item): JsonResponse
    {
        $b = $this->branch($request, 'inventory.manage');
        $menu = MenuItem::query()->where('business_id', $b->business_id)->findOrFail($item);
        $data = $request->validate($this->rules(true) + ['item_variant_id' => ['nullable', 'uuid']]);
        $variant = $data['item_variant_id'] ?? null;
        if ($variant && ! InventoryService::db()->table('item_variants')->where('menu_item_id', $menu->id)->where('id', $variant)->exists()) {
            throw new RuleViolation('variant_not_found', 'That size or variant is not part of this menu item.', 422);
        }
        $r = InventoryService::db()->transaction(fn () => $this->recipes->createDraft($b->business_id,
            ['kind' => 'menu', 'menu_item_id' => $menu->id, 'item_variant_id' => $variant], $data, $request->user()->id, $b->id));

        return ApiResponse::ok($this->present($r), 'Recipe draft created', 201);
    }

    /** "Convert links to recipe" (decision 7): a draft whose lines are the item's M7 stock links, base unit, no loss. */
    public function fromLinks(Request $request, string $item): JsonResponse
    {
        $b = $this->branch($request, 'inventory.manage');
        $menu = MenuItem::query()->where('business_id', $b->business_id)->findOrFail($item);
        $lines = InventoryService::db()->table('menu_item_stock_links')->where('menu_item_id', $menu->id)->orderBy('inventory_item_id')
            ->get(['inventory_item_id', 'quantity_per_sale'])->map(fn ($l) => ['inventory_item_id' => $l->inventory_item_id, 'quantity' => $l->quantity_per_sale])->all();
        if (! $lines) {
            throw new RuleViolation('no_stock_links', 'This menu item has no stock usage to convert.', 422);
        }
        $r = InventoryService::db()->transaction(fn () => $this->recipes->createDraft($b->business_id,
            ['kind' => 'menu', 'menu_item_id' => $menu->id, 'item_variant_id' => null], ['lines' => $lines], $request->user()->id, $b->id));

        return ApiResponse::ok($this->present($r), 'Recipe draft created from stock usage', 201);
    }

    /** Prep recipes (sub-recipes), or every version of one family with ?family_id=. */
    public function index(Request $request): JsonResponse
    {
        $b = $this->branch($request, 'inventory.view');
        $f = $request->validate(['family_id' => ['nullable', 'uuid'], 'status' => ['nullable', 'in:draft,active,archived']]);
        $rows = InventoryService::db()->table('recipes')->where('business_id', $b->business_id)
            ->when($f['family_id'] ?? null, fn ($q, $id) => $q->where('family_id', $id), fn ($q) => $q->where('kind', 'prep'))
            ->when($f['status'] ?? null, fn ($q, $s) => $q->where('status', $s))->orderBy('name')->orderByDesc('version')->limit(500)->get();

        return ApiResponse::ok($rows->map(fn ($r) => $this->present($r, false))->all());
    }

    public function storePrep(Request $request): JsonResponse
    {
        $b = $this->branch($request, 'inventory.manage');
        $data = $request->validate($this->rules(true) + ['name' => ['required_without:family_id', 'nullable', 'string', 'max:120'], 'family_id' => ['nullable', 'uuid'], 'output_item_id' => ['nullable', 'uuid']]);
        if (! empty($data['family_id'])) {
            $prev = InventoryService::db()->table('recipes')->where('business_id', $b->business_id)->where('family_id', $data['family_id'])->where('kind', 'prep')
                ->orderByDesc('version')->first() ?? throw new RuleViolation('recipe_not_found', 'Recipe not found.', 404);
            $data['name'] ??= $prev->name;
        }
        $r = InventoryService::db()->transaction(fn () => $this->recipes->createDraft($b->business_id,
            ['kind' => 'prep', 'family_id' => $data['family_id'] ?? null, 'name' => trim($data['name'])], $data, $request->user()->id, $b->id));

        return ApiResponse::ok($this->present($r), 'Prep recipe draft created', 201);
    }

    public function show(Request $request, string $recipe): JsonResponse
    {
        $b = $this->branch($request, 'inventory.view');

        return ApiResponse::ok($this->present($this->find($b, $recipe)));
    }

    public function update(Request $request, string $recipe): JsonResponse
    {
        $b = $this->branch($request, 'inventory.manage');
        $data = $request->validate($this->rules(false) + ['name' => ['sometimes', 'string', 'max:120'], 'output_item_id' => ['sometimes', 'nullable', 'uuid']]);
        InventoryService::db()->transaction(fn () => $this->recipes->updateDraft($this->find($b, $recipe), $data, $b->id));

        return ApiResponse::ok($this->present($this->find($b, $recipe)), 'Recipe saved');
    }

    public function activate(Request $request, string $recipe): JsonResponse
    {
        $b = $this->branch($request, 'inventory.manage');
        InventoryService::db()->transaction(fn () => $this->recipes->activate($this->find($b, $recipe), $b->id));

        return ApiResponse::ok($this->present($this->find($b, $recipe)), 'Recipe active');
    }

    public function archive(Request $request, string $recipe): JsonResponse
    {
        $b = $this->branch($request, 'inventory.manage');
        InventoryService::db()->transaction(fn () => $this->recipes->archive($this->find($b, $recipe), $b->id));

        return ApiResponse::ok($this->present($this->find($b, $recipe)), 'Recipe archived');
    }

    public function cost(Request $request, string $recipe): JsonResponse
    {
        $b = $this->branch($request, 'inventory.view');

        return ApiResponse::ok($this->recipes->cost($this->find($b, $recipe), $b));
    }

    /** Food cost and margin for every menu item with an active recipe, in this branch's prices. */
    public function foodCost(Request $request, string $branch): JsonResponse
    {
        $b = $this->branch($request, 'inventory.view', $branch);
        $rows = InventoryService::db()->table('recipes as r')->join('menu_items as m', 'm.id', '=', 'r.menu_item_id')
            ->leftJoin('item_variants as v', 'v.id', '=', 'r.item_variant_id')
            ->where('r.business_id', $b->business_id)->where('r.kind', 'menu')->where('r.status', 'active')->whereNull('m.archived_at')
            ->orderBy('m.name')->orderBy('v.name')->limit(1000)->get(['r.*', 'm.name as menu_item_name', 'v.name as variant_name']);

        return ApiResponse::ok($rows->map(function ($r) use ($b) {
            $c = $this->recipes->cost($r, $b);

            return ['recipe_id' => $r->id, 'menu_item_id' => $r->menu_item_id, 'menu_item_name' => $r->menu_item_name, 'item_variant_id' => $r->item_variant_id,
                'variant_name' => $r->variant_name, 'version' => $r->version, 'cost_per_portion' => $c['cost_per_portion'], 'prices' => $c['prices'],
                'missing_costs' => $c['missing_costs']];
        })->all());
    }

    private function present(object $r, bool $lines = true): array
    {
        $out = ['id' => $r->id, 'family_id' => $r->family_id, 'kind' => $r->kind, 'menu_item_id' => $r->menu_item_id, 'item_variant_id' => $r->item_variant_id,
            'name' => $r->name, 'version' => (int) $r->version, 'status' => $r->status, 'yield_quantity' => (string) $r->yield_quantity, 'notes' => $r->notes, 'output_item_id' => $r->output_item_id ?? null,
            'activated_at' => $r->activated_at, 'created_at' => $r->created_at, 'updated_at' => $r->updated_at];
        if ($lines) {
            $out['lines'] = InventoryService::db()->table('recipe_lines as l')->leftJoin('inventory_items as i', 'i.id', '=', 'l.inventory_item_id')
                ->leftJoin('units_of_measure as u', 'u.id', '=', 'l.unit_id')
                ->leftJoin('recipes as s', fn ($j) => $j->on('s.family_id', '=', 'l.sub_family_id')->where('s.status', 'active'))
                ->where('l.recipe_id', $r->id)->orderBy('l.sort_order')
                ->get(['l.id', 'l.inventory_item_id', 'i.name as item_name', 'i.status as item_status', 'l.sub_family_id', 's.name as sub_recipe_name',
                    'l.quantity', 'l.unit_id', 'u.abbreviation as unit', 'l.base_quantity', 'l.loss_percent', 'l.note'])
                ->map(fn ($l) => (array) $l + ['sub_recipe_active' => $l->sub_family_id ? $l->sub_recipe_name !== null : null])->all();
        }

        return $out;
    }
}
