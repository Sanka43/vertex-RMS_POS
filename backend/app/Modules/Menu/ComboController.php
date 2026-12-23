<?php

namespace App\Modules\Menu;

use App\Core\Audit\Audit;
use App\Core\Http\ApiResponse;
use App\Core\Http\RuleViolation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** M10d §d4.2: a combo's groups and choices, replaced as a whole (like modifier groups). Group ids are kept when sent back. */
class ComboController
{
    public function __construct(private MenuScope $scope) {}

    public function update(Request $request, MenuItem $item): JsonResponse
    {
        $this->scope->authorizeManage($request->user(), $item->business_id);
        if (! $item->isCombo()) {
            throw new RuleViolation('not_a_combo', 'Turn this item into a combo first.', 422);
        }
        $data = $request->validate([
            'groups' => ['present', 'array', 'max:10'],
            'groups.*.id' => ['nullable', 'uuid', 'distinct'],
            'groups.*.name' => ['required', 'string', 'max:60'],
            'groups.*.min_select' => ['required', 'integer', 'between:0,10'],
            'groups.*.max_select' => ['required', 'integer', 'between:1,10', 'gte:groups.*.min_select'],
            'groups.*.choices' => ['required', 'array', 'min:1', 'max:30'],
            'groups.*.choices.*.item_variant_id' => ['required', 'uuid'],
            'groups.*.choices.*.price_delta' => ['sometimes', ...MenuScope::MONEY],
            'groups.*.choices.*.is_default' => ['sometimes', 'boolean'],
        ])['groups'];

        $variantIds = collect($data)->pluck('choices')->flatten(1)->pluck('item_variant_id')->unique()->values()->all();
        $variants = ItemVariant::query()->whereIn('id', $variantIds)
            ->whereHas('item', fn ($q) => $q->where('business_id', $item->business_id))->with('item')->get()->keyBy('id');
        $existing = $item->comboGroups()->pluck('id')->flip();

        $errors = [];
        foreach ($data as $i => $group) {
            if (($group['id'] ?? null) && ! $existing->has($group['id'])) {
                $errors["groups.{$i}.id"] = 'This group does not belong to the combo.';
            }
            $seen = [];
            $defaults = 0;
            foreach ($group['choices'] as $j => $choice) {
                $v = $variants->get($choice['item_variant_id']);
                if (! $v) {
                    $errors["groups.{$i}.choices.{$j}.item_variant_id"] = 'The selected item variant is invalid.';
                } elseif ($v->item->isCombo()) {
                    $errors["groups.{$i}.choices.{$j}.item_variant_id"] = 'A combo cannot be part of another combo.';
                }
                if (isset($seen[$choice['item_variant_id']])) {
                    $errors["groups.{$i}.choices.{$j}.item_variant_id"] = 'This choice is listed twice.';
                }
                $seen[$choice['item_variant_id']] = true;
                $defaults += ($choice['is_default'] ?? false) ? 1 : 0;
            }
            if ($defaults > $group['max_select']) {
                $errors["groups.{$i}.choices"] = "At most {$group['max_select']} default choices.";
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        DB::connection('tenant')->transaction(function () use ($item, $data) {
            $before = self::present($item);
            $keep = [];
            foreach ($data as $i => $g) {
                $group = ComboGroup::query()->where('menu_item_id', $item->id)->find($g['id'] ?? null)
                    ?? new ComboGroup(['business_id' => $item->business_id, 'menu_item_id' => $item->id]);
                $group->fill(['name' => $g['name'], 'min_select' => $g['min_select'], 'max_select' => $g['max_select'], 'sort_order' => $i])->save();
                $group->choices()->delete();
                foreach ($g['choices'] as $j => $c) {
                    $group->choices()->create(['item_variant_id' => $c['item_variant_id'], 'price_delta' => $c['price_delta'] ?? '0',
                        'is_default' => $c['is_default'] ?? false, 'sort_order' => $j]);
                }
                $keep[] = $group->id;
            }
            $gone = ComboGroup::query()->where('menu_item_id', $item->id)->whereNotIn('id', $keep)->pluck('id');
            ComboGroupChoice::query()->whereIn('combo_group_id', $gone)->delete();
            ComboGroup::query()->whereIn('id', $gone)->delete();
            $item->unsetRelation('comboGroups');
            Audit::record('combo_groups_changed', $item, ['groups' => $before], ['groups' => self::present($item)]);
        });

        return ApiResponse::ok(MenuItemController::present($item->refresh(), true), 'Combo updated');
    }

    /** Group JSON; choice names come from the component item so the picker needs no second call. */
    public static function present(MenuItem $item): array
    {
        $item->loadMissing('comboGroups.choices.variant.item');

        return $item->comboGroups->map(fn (ComboGroup $g) => $g->only(['id', 'name', 'min_select', 'max_select', 'sort_order']) + [
            'choices' => $g->choices->map(fn (ComboGroupChoice $c) => [
                'item_variant_id' => $c->item_variant_id, 'menu_item_id' => $c->variant->menu_item_id,
                'name' => $c->variant->item->name, 'variant_name' => $c->variant->name,
                'price_delta' => $c->price_delta, 'is_default' => $c->is_default, 'sort_order' => $c->sort_order,
            ])->values()->all(),
        ])->values()->all();
    }
}
