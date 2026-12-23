<?php

namespace App\Modules\Menu;

use App\Core\Audit\Audit;
use App\Core\Authorization\Access;
use App\Core\Http\ApiResponse;
use App\Modules\Business\Branch;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Branch-level menu data: effective prices, availability and item tax links. */
class BranchMenuController
{
    public function __construct(private Access $access) {}

    /** The sellable menu at one branch (what POS reads in M4). Not paginated. */
    public function show(Request $request, Branch $branch): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'menu.view', $branch);
        $filters = $request->validate(['category_id' => ['nullable', 'uuid']]);
        $availableOnly = $request->boolean('available_only');

        $overrides = BranchMenuPrice::query()->where('branch_id', $branch->id)->get()->keyBy('item_variant_id');
        $taxLinks = DB::connection('tenant')->table('menu_item_tax_profiles')->where('branch_id', $branch->id)
            ->orderBy('tax_profile_id')->get()->groupBy('menu_item_id');

        $categories = MenuCategory::query()->where('business_id', $branch->business_id)->whereNull('archived_at')
            ->when($filters['category_id'] ?? null, fn ($q, $id) => $q->whereKey($id))
            ->with(['items' => fn ($q) => $q->whereNull('archived_at')->whereJsonContains('channels', 'pos')->orderBy('sort_order')->orderBy('name'), // M10d §d3.6
                'items.variants',
                'items.modifierGroups' => fn ($q) => $q->whereNull('archived_at'),
                'items.modifierGroups.options', 'items.comboGroups.choices.variant.item'])
            ->orderBy('sort_order')->orderBy('name')->get();

        // M10c §c7: scheduled items outside their window stay listed with available_now false (POS greys them out).
        $off = array_flip(app(MenuScheduleService::class)->unavailable($branch, $categories->flatMap->items->pluck('id')->all()));

        $menu = $categories->map(function (MenuCategory $category) use ($overrides, $taxLinks, $availableOnly, $off) {
            $items = $category->items->map(function (MenuItem $item) use ($overrides, $taxLinks, $availableOnly, $off) {
                $variants = $item->variants->map(function (ItemVariant $v) use ($overrides) {
                    $row = $overrides->get($v->id);

                    return ['id' => $v->id, 'name' => $v->name, 'base_price' => $v->base_price,
                        'price' => $row?->price ?? $v->base_price,
                        'is_overridden' => $row?->price !== null,
                        'is_available' => $v->is_active && ($row?->is_available ?? true)];
                })->when($availableOnly, fn ($c) => $c->where('is_available', true))->values();

                if ($availableOnly && $variants->isEmpty()) {
                    return null;
                }

                return $item->only(['id', 'name', 'item_type', 'is_kitchen_item']) + [
                    'image_url' => MenuImageService::url($item->image_path), 'thumb_url' => MenuImageService::url($item->thumb_path),
                    'available_now' => ! isset($off[$item->id]),
                    'tax_profile_ids' => $taxLinks->get($item->id, collect())->pluck('tax_profile_id')->values()->all(),
                    'variants' => $variants->all(),
                    'kind' => $item->kind ?? 'item', 'combo_groups' => $item->isCombo() ? ComboController::present($item) : [], // M10d d4.10
                    'modifier_groups' => $item->modifierGroups
                        ->map(fn ($g) => MenuItemController::presentGroup($g, $g->pivot->sort_order, true))->all(),
                ];
            })->filter()->values();

            return ['id' => $category->id, 'name' => $category->name, 'sort_order' => $category->sort_order, 'items' => $items->all()];
        })->when($availableOnly, fn ($c) => $c->filter(fn ($cat) => $cat['items'] !== []))->values();

        return ApiResponse::ok(['branch_id' => $branch->id, 'currency' => $branch->currency ?? 'LKR', 'categories' => $menu->all()]);
    }

    /** Bulk upsert of price overrides and availability. `price: null, is_available: true` drops the override. */
    public function prices(Request $request, Branch $branch): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'menu.manage', $branch);
        $rows = $request->validate([
            'prices' => ['required', 'array', 'min:1', 'max:500'],
            'prices.*.item_variant_id' => ['required', 'uuid', 'distinct'],
            'prices.*.price' => ['present', 'nullable', ...MenuScope::MONEY],
            'prices.*.is_available' => ['required', 'boolean'],
        ])['prices'];

        // The variant's item must belong to this branch's business (the one cross-scope rule the DB leaves to us, D18).
        $valid = ItemVariant::query()->join('menu_items as i', 'i.id', '=', 'item_variants.menu_item_id')
            ->where('i.business_id', $branch->business_id)
            ->whereIn('item_variants.id', array_column($rows, 'item_variant_id'))
            ->pluck('item_variants.id')->flip();
        $errors = [];
        foreach ($rows as $i => $row) {
            if (! $valid->has($row['item_variant_id'])) {
                $errors["prices.{$i}.item_variant_id"] = 'The selected item variant id is invalid.';
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        $write = fn () => DB::connection('tenant')->transaction(function () use ($branch, $rows) {
            return array_map(function (array $row) use ($branch) {
                $existing = BranchMenuPrice::query()->where('branch_id', $branch->id)
                    ->where('item_variant_id', $row['item_variant_id'])->lockForUpdate()->first();
                $available = filter_var($row['is_available'], FILTER_VALIDATE_BOOLEAN);

                if ($row['price'] === null && $available) {
                    if ($existing) {
                        $existing->delete();
                        Audit::record('price_removed', $existing, $existing->only(['item_variant_id', 'price', 'is_available']), null, $branch->id);
                    }

                    return ['item_variant_id' => $row['item_variant_id'], 'price' => null, 'is_available' => true, 'updated_at' => now()];
                }

                $price = $existing ?? new BranchMenuPrice(['branch_id' => $branch->id, 'item_variant_id' => $row['item_variant_id']]);
                $price->fill(['price' => $row['price'], 'is_available' => $available]);

                if (! $price->exists) {
                    $price->save();
                    Audit::created($price, $branch->id);
                } else {
                    Audit::saveWithTrail($price, $branch->id);
                }

                return ['item_variant_id' => $price->item_variant_id, 'price' => $price->price, 'is_available' => $price->is_available, 'updated_at' => $price->updated_at];
            }, $rows);
        });

        // Two requests can both see "no override yet" and insert the same (branch, variant).
        // The loser rolls back as a whole; one retry then finds the row and updates it, audit included.
        try {
            $result = $write();
        } catch (UniqueConstraintViolationException) {
            $result = $write();
        }

        return ApiResponse::ok($result, 'Prices updated');
    }

    /** Replace one item's tax links at this branch. */
    public function taxProfiles(Request $request, Branch $branch, MenuItem $item): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'menu.manage', $branch);
        abort_if($item->business_id !== $branch->business_id, 404);

        $ids = $request->validate([
            'tax_profile_ids' => ['present', 'array', 'max:5'],
            'tax_profile_ids.*' => ['uuid', 'distinct', Rule::exists('tenant.branch_tax_profiles', 'id')
                ->where('branch_id', $branch->id)->where('is_active', true)],
        ])['tax_profile_ids'];

        DB::connection('tenant')->transaction(function () use ($branch, $item, $ids) {
            $links = DB::connection('tenant')->table('menu_item_tax_profiles')->where('branch_id', $branch->id)->where('menu_item_id', $item->id);
            $old = (clone $links)->orderBy('tax_profile_id')->pluck('tax_profile_id')->all();
            $links->delete();
            DB::connection('tenant')->table('menu_item_tax_profiles')->insert(array_map(
                fn ($id) => ['branch_id' => $branch->id, 'menu_item_id' => $item->id, 'tax_profile_id' => $id], $ids));
            $new = collect($ids)->sort()->values()->all();

            if ($old !== $new) {
                Audit::record('tax_profiles_changed', $item, ['tax_profile_ids' => $old], ['tax_profile_ids' => $new], $branch->id);
            }
        });

        return ApiResponse::ok(['menu_item_id' => $item->id, 'branch_id' => $branch->id, 'tax_profile_ids' => array_values($ids)], 'Tax profiles updated');
    }
}
