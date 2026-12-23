<?php

namespace App\Modules\Promotions;

use App\Core\Audit\Audit;
use App\Core\Http\ApiResponse;
use App\Modules\Menu\MenuScope;
use App\Modules\Pos\Money;
use App\Modules\Pos\OrderLine;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * M10c §c3: promotions CRUD. Read: menu.view on the business; write: menu.manage (tenant or business scope, like the menu).
 * Audited promotion_created | promotion_updated | promotion_deleted. A promotion already on order lines is soft-deleted.
 */
class PromotionController
{
    public function __construct(private MenuScope $scope) {}

    public function index(Request $request): JsonResponse
    {
        $businessId = $this->scope->businessForList($request);
        $page = Promotion::query()->where('business_id', $businessId)->with('targets')
            ->orderByDesc('active')->orderBy('name')->orderBy('id')->paginate(50);

        return ApiResponse::ok(array_map(fn ($p) => $this->present($p), $page->items()), meta: MenuScope::pageMeta($page));
    }

    public function show(Request $request, Promotion $promotion): JsonResponse
    {
        $this->scope->authorizeView($request->user(), $promotion->business_id);

        return ApiResponse::ok($this->present($promotion->load('targets')));
    }

    public function store(Request $request): JsonResponse
    {
        $businessId = $request->validate(['business_id' => ['required', 'uuid', Rule::exists('tenant.businesses', 'id')]])['business_id'];
        $this->scope->authorizeManage($request->user(), $businessId);
        $data = $this->validated($request, $businessId, null);

        $promotion = DB::connection('tenant')->transaction(function () use ($request, $businessId, $data) {
            $promotion = Promotion::create(self::fields($data) + ['business_id' => $businessId, 'created_by' => $request->user()->id]);
            $this->syncTargets($promotion, $data['item_ids'] ?? [], $data['category_ids'] ?? []);
            Audit::record('promotion_created', $promotion, null, $this->present($promotion->load('targets')), $promotion->branch_id);

            return $promotion;
        });

        return ApiResponse::ok($this->present($promotion), 'Promotion created', 201);
    }

    public function update(Request $request, Promotion $promotion): JsonResponse
    {
        $this->scope->authorizeManage($request->user(), $promotion->business_id);
        $data = $this->validated($request, $promotion->business_id, $promotion->load('targets'));

        DB::connection('tenant')->transaction(function () use ($promotion, $data) {
            $old = $this->present($promotion);
            $promotion->fill(self::fields($data))->save();
            if (array_key_exists('item_ids', $data) || array_key_exists('category_ids', $data)) {
                $this->syncTargets($promotion, $data['item_ids'] ?? self::ids($promotion, 'menu_item_id'),
                    $data['category_ids'] ?? self::ids($promotion, 'menu_category_id'));
            }
            $new = $this->present($promotion->load('targets'));
            $changed = array_keys(array_filter($new, fn ($v, $k) => $old[$k] !== $v, ARRAY_FILTER_USE_BOTH));
            Audit::record('promotion_updated', $promotion, array_intersect_key($old, array_flip($changed)),
                array_intersect_key($new, array_flip($changed)), $promotion->branch_id);
        });

        return ApiResponse::ok($this->present($promotion), 'Promotion updated');
    }

    public function destroy(Request $request, Promotion $promotion): JsonResponse
    {
        $this->scope->authorizeManage($request->user(), $promotion->business_id);

        $soft = DB::connection('tenant')->transaction(function () use ($promotion) {
            $old = $this->present($promotion->load('targets'));
            $inUse = OrderLine::withTrashed()->where('promotion_id', $promotion->id)->exists();
            Audit::record('promotion_deleted', $promotion, $old, ['soft' => $inUse], $promotion->branch_id);
            $inUse ? $promotion->delete() : $promotion->forceDelete();

            return $inUse;
        });

        return ApiResponse::ok(['id' => $promotion->id, 'kept_for_history' => $soft], 'Promotion deleted');
    }

    // ----

    private function validated(Request $request, string $businessId, ?Promotion $current): array
    {
        $req = $current ? 'sometimes' : 'required';
        $type = $request->input('type', $current?->type);
        $data = $request->validate([
            'name' => [$req, 'string', 'max:80'],
            'type' => [$req, 'in:percent,fixed'],
            'value' => [$req, 'numeric', 'decimal:0,2', 'min:0.01', 'max:'.($type === 'percent' ? '100' : Money::MAX)],
            'branch_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('tenant.branches', 'id')->where('business_id', $businessId)],
            'starts_at' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'ends_at' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'weekdays' => ['sometimes', 'nullable', 'array', 'min:1', 'max:7'],
            'weekdays.*' => ['integer', 'between:1,7', 'distinct'],
            'time_from' => ['sometimes', 'nullable', 'date_format:H:i'],
            'time_to' => ['sometimes', 'nullable', 'date_format:H:i'],
            'active' => ['sometimes', 'boolean'],
            'item_ids' => [$current ? 'sometimes' : 'nullable', 'array', 'max:500'],
            'item_ids.*' => ['uuid', 'distinct', Rule::exists('tenant.menu_items', 'id')->where('business_id', $businessId)],
            'category_ids' => [$current ? 'sometimes' : 'nullable', 'array', 'max:200'],
            'category_ids.*' => ['uuid', 'distinct', Rule::exists('tenant.menu_categories', 'id')->where('business_id', $businessId)],
        ]);

        // Cross-field rules on the merged result (PATCH may send one side only).
        $merged = $data + ($current ? [
            'starts_at' => $current->starts_at?->toDateString(), 'ends_at' => $current->ends_at?->toDateString(),
            'time_from' => self::hm($current->time_from), 'time_to' => self::hm($current->time_to),
            'item_ids' => self::ids($current, 'menu_item_id'), 'category_ids' => self::ids($current, 'menu_category_id'),
        ] : []);
        $errors = [];
        if (($merged['starts_at'] ?? null) && ($merged['ends_at'] ?? null) && $merged['ends_at'] < $merged['starts_at']) {
            $errors['ends_at'] = 'The end date must be on or after the start date.';
        }
        if (empty($merged['time_from']) !== empty($merged['time_to'])) {
            $errors[empty($merged['time_from']) ? 'time_from' : 'time_to'] = 'Give both the start and end time, or neither.';
        } elseif (! empty($merged['time_from']) && $merged['time_from'] === $merged['time_to']) {
            $errors['time_to'] = 'The end time must differ from the start time.';
        }
        if (empty($merged['item_ids']) && empty($merged['category_ids'])) {
            $errors['item_ids'] = 'Choose at least one item or category.';
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $data;
    }

    private static function fields(array $data): array
    {
        $out = array_intersect_key($data, array_flip(['name', 'type', 'branch_id', 'starts_at', 'ends_at', 'time_from', 'time_to', 'active']));
        if (array_key_exists('value', $data)) {
            $out['value'] = Money::str(Money::of($data['value']));
        }
        if (array_key_exists('weekdays', $data)) {
            $days = $data['weekdays'] === null ? null : array_map('intval', $data['weekdays']);
            if ($days !== null) {
                sort($days);
            }
            $out['weekdays'] = $days === null || count($days) === 7 ? null : $days;
        }

        return $out;
    }

    private function syncTargets(Promotion $promotion, array $itemIds, array $categoryIds): void
    {
        $promotion->targets()->delete();
        foreach (array_unique($itemIds) as $id) {
            $promotion->targets()->create(['menu_item_id' => $id]);
        }
        foreach (array_unique($categoryIds) as $id) {
            $promotion->targets()->create(['menu_category_id' => $id]);
        }
    }

    private static function ids(Promotion $p, string $col): array
    {
        return $p->targets->pluck($col)->filter()->sort()->values()->all();
    }

    private static function hm(?string $t): ?string
    {
        return $t === null ? null : substr($t, 0, 5);
    }

    private function present(Promotion $p): array
    {
        return [
            'id' => $p->id, 'business_id' => $p->business_id, 'branch_id' => $p->branch_id, 'name' => $p->name,
            'type' => $p->type, 'value' => Money::str(Money::of($p->value)),
            'starts_at' => $p->starts_at?->toDateString(), 'ends_at' => $p->ends_at?->toDateString(),
            'weekdays' => $p->weekdays, 'time_from' => self::hm($p->time_from), 'time_to' => self::hm($p->time_to),
            'active' => (bool) $p->active,
            'item_ids' => self::ids($p, 'menu_item_id'), 'category_ids' => self::ids($p, 'menu_category_id'),
        ];
    }
}
