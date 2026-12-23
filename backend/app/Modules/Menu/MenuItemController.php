<?php

namespace App\Modules\Menu;

use App\Core\Audit\Audit;
use App\Core\Http\ApiResponse;
use App\Core\Http\RuleViolation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

class MenuItemController
{
    public function __construct(private MenuScope $scope) {}

    public function index(Request $request): JsonResponse
    {
        $businessId = $this->scope->businessForList($request);
        $filters = $request->validate(['category_id' => ['nullable', 'uuid'], 'search' => ['nullable', 'string', 'max:100']]);

        $page = MenuItem::query()->where('business_id', $businessId)
            ->with(['variants', 'category:id,name'])
            ->unless($this->scope->includeArchived($request, $businessId), fn ($q) => $q->whereNull('archived_at'))
            ->when($filters['category_id'] ?? null, fn ($q, $id) => $q->where('category_id', $id))
            ->when($filters['search'] ?? null, fn ($q, $s) => $q->where(fn ($w) => $w
                ->whereRaw('name ilike ?', ['%'.addcslashes($s, '%_\\').'%'])
                ->orWhereRaw('sku ilike ?', ['%'.addcslashes($s, '%_\\').'%'])))
            ->orderBy('sort_order')->orderBy('name')
            ->paginate(50);

        return ApiResponse::ok(collect($page->items())->map(fn ($item) => self::present($item, false))->all(), meta: MenuScope::pageMeta($page));
    }

    public function show(Request $request, MenuItem $item): JsonResponse
    {
        $this->scope->authorizeView($request->user(), $item->business_id);

        return ApiResponse::ok(self::present($item, true));
    }

    public function store(Request $request): JsonResponse
    {
        $businessId = $request->validate(['business_id' => ['required', 'uuid', Rule::exists('tenant.businesses', 'id')]])['business_id'];
        $this->scope->authorizeManage($request->user(), $businessId);

        $data = $request->validate($this->rules($businessId, null) + [
            'variants' => ['sometimes', 'array', 'min:1', 'max:20'],
            'variants.*.name' => ['required', 'string', 'max:60', 'distinct:ignore_case'],
            'variants.*.base_price' => ['required', ...MenuScope::MONEY],
            'variants.*.sort_order' => ['sometimes', 'integer', 'between:0,9999'],
            'base_price' => ['required_without:variants', ...MenuScope::MONEY],
            'modifier_group_ids' => ['sometimes', 'array', 'max:20'],
            'modifier_group_ids.*' => ['uuid', 'distinct', $this->activeGroupOf($businessId)],
        ]);
        $this->assertCategoryOpen($data['category_id']);

        $item = DB::connection('tenant')->transaction(function () use ($businessId, $data) {
            $item = MenuItem::create(array_intersect_key($data, array_flip(self::FIELDS)) + ['business_id' => $businessId]);
            $variants = $data['variants'] ?? [['name' => 'Regular', 'base_price' => $data['base_price']]];
            $item->variants()->createMany($variants);
            $this->writeGroups($item, $data['modifier_group_ids'] ?? []);
            Audit::record('created', $item, null, $item->attributesToArray() + [
                'variants' => $variants, 'modifier_group_ids' => $data['modifier_group_ids'] ?? [],
            ]);

            return $item;
        });

        return ApiResponse::ok(self::present($item->refresh(), true), 'Item created', 201);
    }

    public function update(Request $request, MenuItem $item): JsonResponse
    {
        $this->scope->authorizeManage($request->user(), $item->business_id);
        $data = $request->validate($this->rules($item->business_id, $item));

        if (isset($data['category_id']) && $data['category_id'] !== $item->category_id) {
            $this->assertCategoryOpen($data['category_id']);
        }

        // M10d §d4.2: no nesting, so an item that is already a combo choice cannot become a combo.
        if (($data['kind'] ?? null) === 'combo' && ! $item->isCombo() && ComboGroupChoice::query()
            ->whereIn('item_variant_id', $item->variants()->pluck('id'))->exists()) {
            throw new RuleViolation('combo_nesting', 'This item is a choice in another combo, so it cannot be a combo.', 422);
        }

        $item->fill($data);
        Audit::saveWithTrail($item);

        return ApiResponse::ok(self::present($item->refresh(), true), 'Item updated');
    }

    /** M10d §d3.2: upload or replace the item's image; old files are deleted after the row is saved. */
    public function uploadImage(Request $request, MenuItem $item, MenuImageService $images): JsonResponse
    {
        $this->scope->authorizeManage($request->user(), $item->business_id);
        $file = $request->validate(['image' => ['required', 'file', 'max:2048', 'mimes:jpg,jpeg,png,webp']])['image'];
        $old = [$item->image_path, $item->thumb_path];
        $paths = $images->store($file);
        try {
            DB::connection('tenant')->transaction(function () use ($item, $paths, $old) {
                $item->forceFill($paths)->save();
                Audit::record('menu_item_image_updated', $item, ['image_path' => $old[0]], ['image_path' => $paths['image_path']]);
            });
        } catch (\Throwable $e) {
            $images->delete(...array_values($paths));
            throw $e;
        }
        $images->delete(...$old);

        return ApiResponse::ok(self::present($item->refresh(), true), 'Image saved');
    }

    public function deleteImage(Request $request, MenuItem $item, MenuImageService $images): JsonResponse
    {
        $this->scope->authorizeManage($request->user(), $item->business_id);
        $old = [$item->image_path, $item->thumb_path];
        if ($old[0] !== null) {
            DB::connection('tenant')->transaction(function () use ($item, $old) {
                $item->forceFill(['image_path' => null, 'thumb_path' => null])->save();
                Audit::record('menu_item_image_removed', $item, ['image_path' => $old[0]], null);
            });
            $images->delete(...$old);
        }

        return ApiResponse::ok(self::present($item->refresh(), true), 'Image removed');
    }

    public function archive(Request $request, MenuItem $item): JsonResponse
    {
        $this->scope->authorizeManage($request->user(), $item->business_id);
        $item->archived_at ??= now();
        Audit::saveWithTrail($item);

        return ApiResponse::ok(self::present($item->refresh(), true), 'Item archived');
    }

    public function restore(Request $request, MenuItem $item): JsonResponse
    {
        $this->scope->authorizeManage($request->user(), $item->business_id);
        $this->assertCategoryOpen($item->category_id);
        $item->archived_at = null;
        Audit::saveWithTrail($item);

        return ApiResponse::ok(self::present($item->refresh(), true), 'Item restored');
    }

    public function modifierGroups(Request $request, MenuItem $item): JsonResponse
    {
        $this->scope->authorizeManage($request->user(), $item->business_id);
        $ids = $request->validate([
            'modifier_group_ids' => ['present', 'array', 'max:20'],
            'modifier_group_ids.*' => ['uuid', 'distinct', $this->activeGroupOf($item->business_id)],
        ])['modifier_group_ids'];

        DB::connection('tenant')->transaction(function () use ($item, $ids) {
            $old = DB::connection('tenant')->table('menu_item_modifier_groups')->where('menu_item_id', $item->id)
                ->orderBy('sort_order')->pluck('modifier_group_id')->all();
            $this->writeGroups($item, $ids);
            if ($old !== $ids) {
                Audit::record('modifier_groups_changed', $item, ['modifier_group_ids' => $old], ['modifier_group_ids' => $ids]);
            }
        });

        return ApiResponse::ok(self::present($item->refresh(), true), 'Item updated');
    }

    public function storeVariant(Request $request, MenuItem $item): JsonResponse
    {
        $this->scope->authorizeManage($request->user(), $item->business_id);
        $data = $request->validate($this->variantRules($item, null));

        $variant = DB::connection('tenant')->transaction(function () use ($item, $data) {
            $variant = $item->variants()->create($data);
            Audit::created($variant);

            return $variant;
        });

        return ApiResponse::ok($variant->refresh(), 'Variant created', 201);
    }

    public function updateVariant(Request $request, MenuItem $item, string $variant): JsonResponse
    {
        $this->scope->authorizeManage($request->user(), $item->business_id);
        $variant = ItemVariant::query()->where('menu_item_id', $item->id)->findOrFail($variant);
        $variant->fill($request->validate($this->variantRules($item, $variant)));

        DB::connection('tenant')->transaction(function () use ($item, $variant) {
            $deactivating = $variant->isDirty('is_active') && ! $variant->is_active;
            if ($deactivating && ! ItemVariant::query()->where('menu_item_id', $item->id)
                ->where('id', '!=', $variant->id)->where('is_active', true)->lockForUpdate()->exists()) {
                throw new RuleViolation('last_active_variant', 'An item needs at least one active variant.');
            }
            Audit::saveWithTrail($variant);
        });

        return ApiResponse::ok($variant->refresh(), 'Variant updated');
    }

    /** Item JSON (§5.2). Modifier groups only on single-item reads; archived groups are left out. */
    public static function present(MenuItem $item, bool $withGroups, bool $activeOptionsOnly = false): array
    {
        $item->loadMissing(['variants', 'category:id,name']);
        $data = $item->only(['id', 'business_id', 'category_id']) + ['category_name' => $item->category?->name]
            + $item->only(['name', 'sku', 'description', 'item_type', 'is_kitchen_item', 'sort_order', 'prep_minutes', 'archived_at']) + ['kind' => $item->kind ?? 'item']
            + ['channels' => $item->channels ?? MenuItem::CHANNELS, 'image_url' => MenuImageService::url($item->image_path), 'thumb_url' => MenuImageService::url($item->thumb_path)]
            + ['variants' => $item->variants->map(fn ($v) => $v->only(['id', 'name', 'base_price', 'sort_order', 'is_active']))->all()];

        if ($withGroups) {
            $item->loadMissing(['modifierGroups' => fn ($q) => $q->whereNull('archived_at'), 'modifierGroups.options']);
            $data['modifier_groups'] = $item->modifierGroups->map(fn ($g) => self::presentGroup($g, $g->pivot->sort_order, $activeOptionsOnly))->all();
            $data['combo_groups'] = $item->isCombo() ? ComboController::present($item) : [];
        }

        return $data + ['created_at' => $item->created_at, 'updated_at' => $item->updated_at];
    }

    public static function presentGroup(ModifierGroup $group, int $sortOrder, bool $activeOptionsOnly): array
    {
        $options = $activeOptionsOnly ? $group->options->where('is_active', true) : $group->options;

        return $group->only(['id', 'name', 'min_select', 'max_select']) + ['sort_order' => $sortOrder,
            'options' => $options->map(fn ($o) => $o->only(['id', 'name', 'price_delta', 'sort_order', 'is_active']))->values()->all()];
    }

    private const FIELDS = ['category_id', 'name', 'sku', 'description', 'item_type', 'is_kitchen_item', 'sort_order', 'prep_minutes', 'channels', 'kind'];

    private function rules(string $businessId, ?MenuItem $item): array
    {
        $required = $item ? 'sometimes' : 'required';

        return [
            // Another business's category fails here as "invalid", never 403/404.
            'category_id' => [$required, 'uuid', Rule::exists('tenant.menu_categories', 'id')->where('business_id', $businessId)],
            'name' => [$required, 'string', 'max:150'],
            'sku' => ['nullable', 'alpha_dash', 'max:40', Rule::unique('tenant.menu_items', 'sku')->where('business_id', $businessId)->ignore($item?->id)],
            'description' => ['nullable', 'string', 'max:1000'],
            'item_type' => ['sometimes', Rule::in(['food', 'beverage', 'other'])],
            'is_kitchen_item' => ['sometimes', 'boolean'],
            'prep_minutes' => ['sometimes', 'nullable', 'integer', 'between:1,240'],
            'sort_order' => ['sometimes', 'integer', 'between:0,9999'],
            'channels' => ['sometimes', 'array', 'min:1'],
            'channels.*' => ['distinct', Rule::in(MenuItem::CHANNELS)],
            'kind' => ['sometimes', Rule::in(MenuItem::KINDS)], // M10d §d4.1
        ];
    }

    private function variantRules(MenuItem $item, ?ItemVariant $variant): array
    {
        $required = $variant ? 'sometimes' : 'required';

        return [
            'name' => [$required, 'string', 'max:60', MenuScope::uniqueCi('item_variants', 'name', ['menu_item_id' => $item->id], $variant?->id)],
            'base_price' => [$required, ...MenuScope::MONEY],
            'sort_order' => ['sometimes', 'integer', 'between:0,9999'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    private function activeGroupOf(string $businessId): Exists
    {
        return Rule::exists('tenant.modifier_groups', 'id')->where('business_id', $businessId)->whereNull('archived_at');
    }

    private function assertCategoryOpen(string $categoryId): void
    {
        if (MenuCategory::query()->whereKey($categoryId)->whereNotNull('archived_at')->exists()) {
            throw new RuleViolation('parent_archived', 'The category is archived.');
        }
    }

    /** Replace the item's groups; order = position. business_id is filled here (D18), never by clients. */
    private function writeGroups(MenuItem $item, array $ids): void
    {
        $db = DB::connection('tenant');
        $db->table('menu_item_modifier_groups')->where('menu_item_id', $item->id)->delete();
        $db->table('menu_item_modifier_groups')->insert(array_map(fn ($id, $i) => [
            'menu_item_id' => $item->id, 'modifier_group_id' => $id, 'business_id' => $item->business_id, 'sort_order' => $i,
        ], $ids, array_keys($ids)));
        $item->unsetRelation('modifierGroups');
    }
}
