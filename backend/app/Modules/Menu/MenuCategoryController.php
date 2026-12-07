<?php

namespace App\Modules\Menu;

use App\Core\Audit\Audit;
use App\Core\Http\ApiResponse;
use App\Core\Http\RuleViolation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class MenuCategoryController
{
    public function __construct(private MenuScope $scope) {}

    public function index(Request $request): JsonResponse
    {
        $businessId = $this->scope->businessForList($request);
        $page = MenuCategory::query()->where('business_id', $businessId)
            ->unless($this->scope->includeArchived($request, $businessId), fn ($q) => $q->whereNull('archived_at'))
            ->withCount(['items as item_count' => fn ($q) => $q->whereNull('archived_at')])
            ->orderBy('sort_order')->orderBy('name')
            ->paginate(50);

        return ApiResponse::ok($page->items(), meta: MenuScope::pageMeta($page));
    }

    public function store(Request $request): JsonResponse
    {
        $businessId = $request->validate(['business_id' => ['required', 'uuid', Rule::exists('tenant.businesses', 'id')]])['business_id'];
        $this->scope->authorizeManage($request->user(), $businessId);
        $data = $request->validate($this->rules($businessId, null));

        $category = DB::connection('tenant')->transaction(function () use ($businessId, $data) {
            $category = MenuCategory::create($data + ['business_id' => $businessId]);
            Audit::created($category);

            return $category;
        });

        return ApiResponse::ok($this->present($category), 'Category created', 201);
    }

    public function update(Request $request, MenuCategory $category): JsonResponse
    {
        $this->scope->authorizeManage($request->user(), $category->business_id);
        $category->fill($request->validate($this->rules($category->business_id, $category)));
        Audit::saveWithTrail($category);

        return ApiResponse::ok($this->present($category), 'Category updated');
    }

    public function archive(Request $request, MenuCategory $category): JsonResponse
    {
        $this->scope->authorizeManage($request->user(), $category->business_id);

        if ($category->items()->whereNull('archived_at')->exists()) {
            throw new RuleViolation('category_has_items', 'Archive or move the items in this category first.');
        }

        $category->archived_at ??= now();
        Audit::saveWithTrail($category);

        return ApiResponse::ok($this->present($category), 'Category archived');
    }

    public function restore(Request $request, MenuCategory $category): JsonResponse
    {
        $this->scope->authorizeManage($request->user(), $category->business_id);
        $category->archived_at = null;
        Audit::saveWithTrail($category);

        return ApiResponse::ok($this->present($category), 'Category restored');
    }

    private function present(MenuCategory $category): MenuCategory
    {
        return $category->refresh()->loadCount(['items as item_count' => fn ($q) => $q->whereNull('archived_at')]);
    }

    private function rules(string $businessId, ?MenuCategory $category): array
    {
        $required = $category ? 'sometimes' : 'required';

        return [
            'name' => [$required, 'string', 'max:100', MenuScope::uniqueCi('menu_categories', 'name', ['business_id' => $businessId], $category?->id)],
            'description' => ['nullable', 'string', 'max:255'],
            'sort_order' => ['sometimes', 'integer', 'between:0,9999'],
        ];
    }
}
