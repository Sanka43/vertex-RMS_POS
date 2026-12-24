<?php

namespace App\Modules\Inventory;

use App\Core\Audit\Audit;
use App\Core\Http\RuleViolation;
use App\Modules\Business\Branch;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Str;

/**
 * Recipes (docs/m11-spec.md decision 7 + §b): versioned bills of materials per menu item or variant, prep recipes as
 * sub-recipes, yield and preparation loss, food cost from standard_cost (decision 5) and stock usage for sales.
 * Usage per sold unit = Σ base_quantity × 100 / (100 − loss%) ÷ yield, sub-recipes expanded recursively.
 */
class RecipeService
{
    public const MAX_DEPTH = 5;

    private const WORK = 8;

    private static function db()
    {
        return InventoryService::db();
    }

    /** Active recipe for a sold variant: the variant's own first, else the item's all-variant recipe. */
    public function activeFor(string $menuItemId, string $variantId): ?object
    {
        return self::db()->table('recipes')->where('kind', 'menu')->where('status', 'active')->where('menu_item_id', $menuItemId)
            ->where(fn ($q) => $q->where('item_variant_id', $variantId)->orWhereNull('item_variant_id'))
            ->orderByRaw('item_variant_id IS NULL')->first();
    }

    /**
     * Base-unit stock usage for sold quantities of order lines: [order_line_id => qty] → [inventory_item_id => BigDecimal].
     * A line deducts by its active recipe, else by its M7 stock links; combo parts (order_line_components) each do the same
     * for their own item × part quantity, on top of the combo item's own recipe or links (e.g. packaging).
     *
     * @param  array<string, mixed>  $lineQuantities
     * @return array<string, BigDecimal>
     */
    public function usageForLines(array $lineQuantities): array
    {
        if (! $lineQuantities) {
            return [];
        }
        $totals = [];
        $lines = self::db()->table('order_lines')->whereIn('id', array_keys($lineQuantities))->get(['id', 'menu_item_id', 'item_variant_id']);
        $parts = self::db()->table('order_line_components')->whereIn('order_line_id', array_keys($lineQuantities))
            ->get(['order_line_id', 'menu_item_id', 'item_variant_id', 'quantity'])->groupBy('order_line_id');
        foreach ($lines as $l) {
            $sold = BigDecimal::of((string) $lineQuantities[$l->id]);
            $this->sold($l->menu_item_id, $l->item_variant_id, $sold, $totals);
            foreach ($parts->get($l->id, []) as $p) {
                $this->sold($p->menu_item_id, $p->item_variant_id, $sold->multipliedBy(BigDecimal::of((string) $p->quantity)), $totals);
            }
        }
        $out = [];
        foreach ($totals as $id => $q) {
            $q = $q->toScale(InventoryService::SCALE, RoundingMode::HalfUp);
            if (! $q->isZero()) {
                $out[$id] = $q;
            }
        }
        ksort($out);

        return $out;
    }

    private function sold(string $menuItemId, string $variantId, BigDecimal $qty, array &$totals): void
    {
        if ($recipe = $this->activeFor($menuItemId, $variantId)) {
            $this->expand($recipe, $qty, $totals, 0);

            return;
        }
        $links = self::db()->table('menu_item_stock_links as k')->join('inventory_items as i', 'i.id', '=', 'k.inventory_item_id')
            ->where('k.menu_item_id', $menuItemId)->where('i.status', 'active')->get(['k.inventory_item_id', 'k.quantity_per_sale']);
        foreach ($links as $k) {
            $totals[$k->inventory_item_id] = ($totals[$k->inventory_item_id] ?? BigDecimal::zero())->plus($qty->multipliedBy(BigDecimal::of($k->quantity_per_sale)));
        }
    }

    /** Add $portions of $recipe to $totals (unrounded, WORK scale). Inactive stock items are skipped, as with links. */
    private function expand(object $recipe, BigDecimal $portions, array &$totals, int $depth): void
    {
        if ($depth > self::MAX_DEPTH) {
            throw new RuleViolation('recipe_too_deep', 'Sub-recipes are nested too deeply.', 422);
        }
        $per = $portions->dividedBy(BigDecimal::of((string) $recipe->yield_quantity), self::WORK, RoundingMode::HalfUp);
        $lines = self::db()->table('recipe_lines as r')->leftJoin('inventory_items as i', 'i.id', '=', 'r.inventory_item_id')
            ->where('r.recipe_id', $recipe->id)->get(['r.inventory_item_id', 'r.sub_family_id', 'r.base_quantity', 'r.loss_percent', 'i.status']);
        foreach ($lines as $l) {
            $gross = self::gross($l->base_quantity, $l->loss_percent)->multipliedBy($per);
            if ($l->inventory_item_id) {
                if ($l->status === 'active') {
                    $totals[$l->inventory_item_id] = ($totals[$l->inventory_item_id] ?? BigDecimal::zero())->plus($gross);
                }
            } elseif ($sub = self::db()->table('recipes')->where('family_id', $l->sub_family_id)->where('status', 'active')->first()) {
                if ($sub->output_item_id) { // produced into stock (slice d): use the prepared item, not its raw inputs
                    $totals[$sub->output_item_id] = ($totals[$sub->output_item_id] ?? BigDecimal::zero())->plus($gross);
                } else {
                    $this->expand($sub, $gross, $totals, $depth + 1);
                }
            }
        }
    }

    /**
     * Base-unit inputs to make $portions of a recipe (production, slice d): same expansion as a sale, rounded scale 3.
     *
     * @return array<string, BigDecimal>
     */
    public function usageForRecipe(object $recipe, BigDecimal $portions): array
    {
        $totals = [];
        $this->expand($recipe, $portions, $totals, 0);
        $out = [];
        foreach ($totals as $id => $q) {
            $q = $q->toScale(InventoryService::SCALE, RoundingMode::HalfUp);
            if ($q->isPositive()) {
                $out[$id] = $q;
            }
        }
        ksort($out);

        return $out;
    }

    /** Quantity before preparation loss: base × 100 / (100 − loss%). */
    public static function gross(mixed $base, mixed $loss): BigDecimal
    {
        $keep = BigDecimal::of(100)->minus(BigDecimal::of((string) $loss));

        return BigDecimal::of((string) $base)->multipliedBy(100)->dividedBy($keep, self::WORK, RoundingMode::HalfUp);
    }

    /**
     * Create a draft version. Menu recipes: one family per (menu item, variant). Prep recipes: a new family, or a new version
     * of $familyId. Lines: [{inventory_item_id|sub_family_id, quantity, unit_id?, loss_percent?, note?}].
     */
    public function createDraft(string $businessId, array $target, array $data, string $userId, ?string $branchId = null): object
    {
        $familyId = $target['family_id'] ?? null;
        if (($target['kind'] ?? 'menu') === 'menu') {
            $familyId = self::db()->table('recipes')->where('kind', 'menu')->where('menu_item_id', $target['menu_item_id'])
                ->where(fn ($q) => isset($target['item_variant_id']) ? $q->where('item_variant_id', $target['item_variant_id']) : $q->whereNull('item_variant_id'))
                ->value('family_id');
        }
        if (self::db()->table('recipes')->where('family_id', $familyId)->where('status', 'draft')->exists()) {
            throw new RuleViolation('recipe_draft_exists', 'This recipe already has a draft version. Edit or archive it first.', 409);
        }
        $familyId ??= (string) Str::uuid7();
        $version = (int) self::db()->table('recipes')->where('family_id', $familyId)->max('version') + 1;
        $id = (string) Str::uuid7();
        self::db()->table('recipes')->insert([
            'id' => $id, 'business_id' => $businessId, 'family_id' => $familyId, 'kind' => $target['kind'] ?? 'menu',
            'menu_item_id' => $target['menu_item_id'] ?? null, 'item_variant_id' => $target['item_variant_id'] ?? null, 'name' => $data['name'] ?? $target['name'] ?? null,
            'version' => $version, 'status' => 'draft', 'yield_quantity' => (string) InventoryService::qty($data['yield_quantity'] ?? 1),
            'notes' => $data['notes'] ?? null, 'created_by' => $userId, 'created_at' => now(), 'updated_at' => now(),
            'output_item_id' => ($target['kind'] ?? 'menu') === 'prep' ? $this->outputItem($businessId, array_key_exists('output_item_id', $data)
                ? $data['output_item_id'] : self::db()->table('recipes')->where('family_id', $familyId)->orderByDesc('version')->value('output_item_id')) : null,
        ]);
        $this->writeLines($businessId, $id, $familyId, $data['lines']);
        $recipe = self::db()->table('recipes')->find($id);
        Audit::record('recipe.created', Recipe::query()->findOrFail($id), null, ['recipe_id' => $id, 'family_id' => $familyId, 'version' => $version, 'lines' => count($data['lines'])], $branchId);

        return $recipe;
    }

    public function updateDraft(object $recipe, array $data, ?string $branchId = null): void
    {
        if ($recipe->status !== 'draft') {
            throw new RuleViolation('recipe_not_editable', 'Only a draft recipe can be edited. Start a new version instead.', 409);
        }
        $set = array_filter(['yield_quantity' => isset($data['yield_quantity']) ? (string) InventoryService::qty($data['yield_quantity']) : null,
            'name' => $recipe->kind === 'prep' ? ($data['name'] ?? null) : null], fn ($v) => $v !== null);
        if (array_key_exists('notes', $data)) {
            $set['notes'] = $data['notes'];
        }
        if ($recipe->kind === 'prep' && array_key_exists('output_item_id', $data)) {
            $set['output_item_id'] = $this->outputItem($recipe->business_id, $data['output_item_id']);
        }
        self::db()->table('recipes')->where('id', $recipe->id)->update($set + ['updated_at' => now()]);
        if (array_key_exists('lines', $data)) {
            self::db()->table('recipe_lines')->where('recipe_id', $recipe->id)->delete();
            $this->writeLines($recipe->business_id, $recipe->id, $recipe->family_id, $data['lines']);
        }
        Audit::record('recipe.updated', Recipe::query()->findOrFail($recipe->id), null, ['recipe_id' => $recipe->id, 'version' => $recipe->version], $branchId);
    }

    /** Activate a draft (or an archived version, to roll back): the family's current active version is archived. */
    public function activate(object $recipe, ?string $branchId = null): void
    {
        if ($recipe->status === 'active') {
            return;
        }
        if (! self::db()->table('recipe_lines')->where('recipe_id', $recipe->id)->exists()) {
            throw new RuleViolation('recipe_empty', 'Add at least one ingredient before activating the recipe.', 422);
        }
        if ($recipe->kind === 'prep') {
            $this->assertNoCycle($recipe->family_id, $recipe->id);
        }
        $old = self::db()->table('recipes')->where('family_id', $recipe->family_id)->where('status', 'active')->lockForUpdate()->value('id');
        self::db()->table('recipes')->where('family_id', $recipe->family_id)->where('status', 'active')->update(['status' => 'archived', 'updated_at' => now()]);
        self::db()->table('recipes')->where('id', $recipe->id)->update(['status' => 'active', 'activated_at' => now(), 'updated_at' => now()]);
        Audit::record('recipe.activated', Recipe::query()->findOrFail($recipe->id), ['active_recipe_id' => $old], ['active_recipe_id' => $recipe->id, 'version' => $recipe->version], $branchId);
    }

    public function archive(object $recipe, ?string $branchId = null): void
    {
        if ($recipe->status === 'archived') {
            return;
        }
        self::db()->table('recipes')->where('id', $recipe->id)->update(['status' => 'archived', 'updated_at' => now()]);
        Audit::record('recipe.archived', Recipe::query()->findOrFail($recipe->id), ['status' => $recipe->status], ['recipe_id' => $recipe->id, 'status' => 'archived'], $branchId);
    }

    /** A prep recipe's output stock item (slice d), or null. */
    private function outputItem(string $businessId, ?string $id): ?string
    {
        if ($id === null) {
            return null;
        }
        if (! InventoryItem::query()->where('business_id', $businessId)->whereKey($id)->exists()) {
            throw new RuleViolation('item_not_found', 'The output stock item is not in this business.', 422);
        }

        return $id;
    }

    private function writeLines(string $businessId, string $recipeId, string $familyId, array $lines): void
    {
        $items = InventoryItem::query()->where('business_id', $businessId)->whereIn('id', array_filter(array_column($lines, 'inventory_item_id')))->get()->keyBy('id');
        foreach (array_values($lines) as $i => $l) {
            $item = null;
            $sub = $l['sub_family_id'] ?? null;
            if (! empty($l['inventory_item_id'])) {
                $item = $items->get($l['inventory_item_id']) ?? throw new RuleViolation('item_not_found', 'A stock item is not in this business.', 422);
                $base = InventoryService::toBase($item, $l['unit_id'] ?? null, $l['quantity']);
            } else {
                if ($sub === $familyId) {
                    throw new RuleViolation('recipe_cycle', 'A recipe cannot use itself.', 422);
                }
                if (! self::db()->table('recipes')->where('business_id', $businessId)->where('family_id', $sub)->where('kind', 'prep')->exists()) {
                    throw new RuleViolation('sub_recipe_not_found', 'Sub-recipe not found. Only prep recipes can be used as sub-recipes.', 422);
                }
                $base = InventoryService::qty($l['quantity']);
            }
            if (! $base->isPositive()) {
                throw new RuleViolation('quantity_invalid', 'A recipe quantity is too small.', 422);
            }
            self::db()->table('recipe_lines')->insert(['id' => (string) Str::uuid7(), 'recipe_id' => $recipeId, 'inventory_item_id' => $item?->id,
                'sub_family_id' => $item ? null : $sub, 'quantity' => (string) InventoryService::qty($l['quantity']), 'unit_id' => $item ? ($l['unit_id'] ?? $item->base_unit_id) : null,
                'base_quantity' => (string) $base, 'loss_percent' => (string) BigDecimal::of((string) ($l['loss_percent'] ?? 0))->toScale(2, RoundingMode::HalfUp),
                'sort_order' => $i, 'note' => $l['note'] ?? null]);
        }
    }

    /** A prep family may not reach itself through active sub-recipes once $recipeId is active. */
    private function assertNoCycle(string $familyId, string $recipeId): void
    {
        $stack = [[$recipeId, 0]];
        while ($stack) {
            [$rid, $depth] = array_pop($stack);
            if ($depth > self::MAX_DEPTH) {
                throw new RuleViolation('recipe_too_deep', 'Sub-recipes are nested too deeply.', 422);
            }
            foreach (self::db()->table('recipe_lines')->where('recipe_id', $rid)->whereNotNull('sub_family_id')->pluck('sub_family_id') as $f) {
                if ($f === $familyId) {
                    throw new RuleViolation('recipe_cycle', 'These sub-recipes use each other in a loop.', 422);
                }
                if ($next = self::db()->table('recipes')->where('family_id', $f)->where('status', 'active')->value('id')) {
                    $stack[] = [$next, $depth + 1];
                }
            }
        }
    }

    /**
     * Food cost of one portion at the branch's average cost (decision 5; standard_cost where no stock-in yet), plus price and gross margin for menu recipes in $branch.
     * Lines without a cost are listed in missing_costs and count as 0.
     */
    public function cost(object $recipe, Branch $branch): array
    {
        $missing = [];
        $lines = [];
        $total = BigDecimal::zero();
        $rows = self::db()->table('recipe_lines as r')->leftJoin('inventory_items as i', 'i.id', '=', 'r.inventory_item_id')
            ->leftJoin('units_of_measure as u', 'u.id', '=', 'r.unit_id')->where('r.recipe_id', $recipe->id)->orderBy('r.sort_order')
            ->get(['r.id', 'r.inventory_item_id', 'r.sub_family_id', 'r.quantity', 'r.base_quantity', 'r.loss_percent', 'u.abbreviation as unit',
                'i.name', 'i.standard_cost']);
        $costs = InventoryService::branchCosts($branch->id, $rows->pluck('inventory_item_id')->filter()->all());
        foreach ($rows as $r) {
            $gross = self::gross($r->base_quantity, $r->loss_percent);
            if ($r->inventory_item_id) {
                $unit = $costs[$r->inventory_item_id] ?? null;
                $name = $r->name;
                if ($unit === null) {
                    $missing[] = $r->name;
                }
            } else {
                $sub = self::db()->table('recipes')->where('family_id', $r->sub_family_id)->where('status', 'active')->first()
                    ?? self::db()->table('recipes')->where('family_id', $r->sub_family_id)->orderByDesc('version')->first();
                $c = $this->cost($sub, $branch);
                $unit = BigDecimal::of($c['cost_per_portion']);
                $missing = array_merge($missing, $c['missing_costs']);
                $name = $sub->name;
            }
            $lineCost = $unit?->multipliedBy($gross) ?? BigDecimal::zero();
            $total = $total->plus($lineCost);
            $lines[] = ['id' => $r->id, 'name' => $name, 'inventory_item_id' => $r->inventory_item_id, 'sub_family_id' => $r->sub_family_id,
                'quantity' => (string) $r->quantity, 'unit' => $r->unit, 'loss_percent' => (string) $r->loss_percent,
                'gross_base_quantity' => (string) $gross->toScale(3, RoundingMode::HalfUp),
                'unit_cost' => $unit === null ? null : (string) $unit->toScale(4, RoundingMode::HalfUp), 'line_cost' => (string) $lineCost->toScale(2, RoundingMode::HalfUp)];
        }
        $perPortion = $total->dividedBy(BigDecimal::of((string) $recipe->yield_quantity), 4, RoundingMode::HalfUp);
        $out = ['recipe_id' => $recipe->id, 'yield_quantity' => (string) $recipe->yield_quantity, 'batch_cost' => (string) $total->toScale(2, RoundingMode::HalfUp),
            'cost_per_portion' => (string) $perPortion, 'lines' => $lines, 'missing_costs' => array_values(array_unique($missing))];
        if ($recipe->kind === 'menu') {
            $out += $this->margin($recipe, $branch, $perPortion);
        }

        return $out;
    }

    /** Price per variant (branch price, else base price; tax-inclusive as entered) and gross margin = (price − cost) / price. */
    private function margin(object $recipe, Branch $branch, BigDecimal $cost): array
    {
        $variants = self::db()->table('item_variants as v')
            ->leftJoin('branch_menu_prices as p', fn ($j) => $j->on('p.item_variant_id', '=', 'v.id')->where('p.branch_id', $branch->id))
            ->where('v.menu_item_id', $recipe->menu_item_id)->when($recipe->item_variant_id, fn ($q) => $q->where('v.id', $recipe->item_variant_id))
            ->orderBy('v.sort_order')->get(['v.id', 'v.name', 'v.base_price', 'p.price']);

        return ['prices' => $variants->map(function ($v) use ($cost) {
            $price = BigDecimal::of((string) ($v->price ?? $v->base_price));
            $profit = $price->minus($cost);

            return ['item_variant_id' => $v->id, 'variant_name' => $v->name, 'price' => (string) $price->toScale(2),
                'gross_profit' => (string) $profit->toScale(2, RoundingMode::HalfUp),
                'food_cost_percent' => $price->isZero() ? null : (string) $cost->multipliedBy(100)->dividedBy($price, 2, RoundingMode::HalfUp),
                'gross_margin_percent' => $price->isZero() ? null : (string) $profit->multipliedBy(100)->dividedBy($price, 2, RoundingMode::HalfUp)];
        })->all()];
    }
}
