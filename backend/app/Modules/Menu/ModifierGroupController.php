<?php

namespace App\Modules\Menu;

use App\Core\Audit\Audit;
use App\Core\Http\ApiResponse;
use App\Core\Http\RuleViolation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ModifierGroupController
{
    public function __construct(private MenuScope $scope) {}

    public function index(Request $request): JsonResponse
    {
        $businessId = $this->scope->businessForList($request);
        $page = ModifierGroup::query()->where('business_id', $businessId)
            ->unless($this->scope->includeArchived($request, $businessId), fn ($q) => $q->whereNull('archived_at'))
            ->with('options')->withCount('items as item_count')
            ->orderBy('name')
            ->paginate(50);

        return ApiResponse::ok(collect($page->items())->map(fn ($g) => $this->present($g, false))->all(), meta: MenuScope::pageMeta($page));
    }

    public function show(Request $request, ModifierGroup $group): JsonResponse
    {
        $this->scope->authorizeView($request->user(), $group->business_id);

        return ApiResponse::ok($this->present($group));
    }

    public function store(Request $request): JsonResponse
    {
        $businessId = $request->validate(['business_id' => ['required', 'uuid', Rule::exists('tenant.businesses', 'id')]])['business_id'];
        $this->scope->authorizeManage($request->user(), $businessId);
        $data = $request->validate($this->rules($businessId, null) + [
            'options' => ['sometimes', 'array', 'max:50'],
            'options.*.name' => ['required', 'string', 'max:100', 'distinct:ignore_case'],
            'options.*.price_delta' => ['sometimes', ...MenuScope::MONEY],
            'options.*.sort_order' => ['sometimes', 'integer', 'between:0,9999'],
        ]);
        $this->assertMinMax($data['min_select'] ?? 0, $data['max_select'] ?? 1);
        $this->assertSelectFits($data['max_select'] ?? 1, count($data['options'] ?? []));

        $group = DB::connection('tenant')->transaction(function () use ($businessId, $data) {
            $group = ModifierGroup::create(array_intersect_key($data, array_flip(['name', 'min_select', 'max_select'])) + ['business_id' => $businessId]);
            $group->options()->createMany($data['options'] ?? []);
            Audit::record('created', $group, null, $group->attributesToArray() + ['options' => $data['options'] ?? []]);

            return $group;
        });

        return ApiResponse::ok($this->present($group), 'Modifier group created', 201);
    }

    public function update(Request $request, ModifierGroup $group): JsonResponse
    {
        $this->scope->authorizeManage($request->user(), $group->business_id);
        $group->fill($request->validate($this->rules($group->business_id, $group)));

        $this->assertMinMax($group->min_select, $group->max_select);
        DB::connection('tenant')->transaction(function () use ($group) {
            ModifierGroup::query()->whereKey($group->id)->lockForUpdate()->first();
            $this->assertSelectFits($group->max_select, $group->options()->where('is_active', true)->count());
            Audit::saveWithTrail($group);
        });

        return ApiResponse::ok($this->present($group), 'Modifier group updated');
    }

    public function archive(Request $request, ModifierGroup $group): JsonResponse
    {
        $this->scope->authorizeManage($request->user(), $group->business_id);
        $group->archived_at ??= now();
        Audit::saveWithTrail($group);

        return ApiResponse::ok($this->present($group), 'Modifier group archived');
    }

    public function restore(Request $request, ModifierGroup $group): JsonResponse
    {
        $this->scope->authorizeManage($request->user(), $group->business_id);
        $group->archived_at = null;
        Audit::saveWithTrail($group);

        return ApiResponse::ok($this->present($group), 'Modifier group restored');
    }

    public function storeOption(Request $request, ModifierGroup $group): JsonResponse
    {
        $this->scope->authorizeManage($request->user(), $group->business_id);

        if ($group->archived_at !== null) {
            throw new RuleViolation('parent_archived', 'The modifier group is archived.');
        }

        $data = $request->validate($this->optionRules($group, null));
        $option = DB::connection('tenant')->transaction(function () use ($group, $data) {
            $option = $group->options()->create($data);
            Audit::created($option);

            return $option;
        });

        return ApiResponse::ok($option->refresh(), 'Option created', 201);
    }

    public function updateOption(Request $request, ModifierGroup $group, string $option): JsonResponse
    {
        $this->scope->authorizeManage($request->user(), $group->business_id);
        $option = ModifierOption::query()->where('modifier_group_id', $group->id)->findOrFail($option);
        $option->fill($request->validate($this->optionRules($group, $option)));

        DB::connection('tenant')->transaction(function () use ($group, $option) {
            $locked = ModifierGroup::query()->whereKey($group->id)->lockForUpdate()->firstOrFail();
            if ($option->isDirty('is_active') && ! $option->is_active) {
                $remaining = $locked->options()->where('is_active', true)->where('id', '!=', $option->id)->count();
                $this->assertSelectFits($locked->max_select, $remaining, allowEmpty: false);
            }
            Audit::saveWithTrail($option);
        });

        return ApiResponse::ok($option->refresh(), 'Option updated');
    }

    /**
     * max_select cannot exceed the active option count. An empty new group is allowed so options can be
     * added one at a time; once a group has options, the rule holds.
     */
    private function assertSelectFits(int $maxSelect, int $activeOptions, bool $allowEmpty = true): void
    {
        if (($activeOptions > 0 || ! $allowEmpty) && $maxSelect > $activeOptions) {
            throw new RuleViolation('max_select_exceeds_options', 'max_select is more than the number of active options.');
        }
    }

    private function assertMinMax(int $min, int $max): void
    {
        if ($max < $min) {
            throw ValidationException::withMessages(['max_select' => 'The max select field must be greater than or equal to min select.']);
        }
    }

    private function present(ModifierGroup $group, bool $fresh = true): array
    {
        if ($fresh) {
            $group->refresh()->load('options')->loadCount('items as item_count');
        }

        return ['id' => $group->id, 'business_id' => $group->business_id]
            + MenuItemController::presentGroup($group, 0, false)
            + $group->only(['item_count', 'archived_at', 'created_at', 'updated_at']);
    }

    private function rules(string $businessId, ?ModifierGroup $group): array
    {
        $required = $group ? 'sometimes' : 'required';

        return [
            'name' => [$required, 'string', 'max:100', MenuScope::uniqueCi('modifier_groups', 'name', ['business_id' => $businessId], $group?->id)],
            'min_select' => ['sometimes', 'integer', 'between:0,20'],
            'max_select' => ['sometimes', 'integer', 'between:1,20'],
        ];
    }

    private function optionRules(ModifierGroup $group, ?ModifierOption $option): array
    {
        $required = $option ? 'sometimes' : 'required';

        return [
            'name' => [$required, 'string', 'max:100', MenuScope::uniqueCi('modifier_options', 'name', ['modifier_group_id' => $group->id], $option?->id)],
            'price_delta' => ['sometimes', ...MenuScope::MONEY],
            'sort_order' => ['sometimes', 'integer', 'between:0,9999'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
