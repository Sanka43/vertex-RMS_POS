<?php

use App\Modules\Inventory\InventoryService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../M7/Setup.php';
require_once __DIR__.'/../M5/Setup.php';

/** M11a follow-ups: kitchen wastage picker options (§a) and combo parts on the receipt (decision 1). */
it('lists active stores and items with units for wastage, branch-scoped, and only with inventory.wastage', function () {
    m7Setup($this);
    $rice = ($this->stockItem)('RICE', 'kg');
    $cola = ($this->stockItem)('COLA');
    ($this->req)('manager', 'PUT', "/inventory/items/{$cola}/units", ['branch_id' => $this->main->id, 'units' => [['unit_id' => ($this->unitId)('pack'), 'factor_to_base' => '6']]])->assertOk();
    $u = "{$this->b}/inventory/locations";
    $bar = ($this->req)('manager', 'POST', $u, ['name' => 'Bar store'])->assertCreated()->json('data.id');
    $old = ($this->req)('manager', 'POST', $u, ['name' => 'Old store'])->assertCreated()->json('data.id');
    ($this->req)('manager', 'PATCH', "$u/$old", ['status' => 'inactive'])->assertOk();
    $default = ($this->in)(fn () => InventoryService::defaultLocationId($this->biz, $this->main->id));

    $d = ($this->req)('kitchen', 'GET', "{$this->b}/stock/wastage/options")->assertOk()->json('data');
    expect(collect($d['locations'])->pluck('id')->all())->toBe([$default, $bar]);
    $items = collect($d['items'])->keyBy('id');
    expect($items->keys()->sort()->values()->all())->toBe(collect([$rice, $cola])->sort()->values()->all())
        ->and($items[$cola]['units'])->toBe([
            ['unit_id' => ($this->unitId)('bottle'), 'abbreviation' => 'bottle', 'factor_to_base' => '1.000000'],
            ['unit_id' => ($this->unitId)('pack'), 'abbreviation' => 'pack', 'factor_to_base' => '6.000000']])
        ->and(collect($items[$rice]['units'])->pluck('factor_to_base', 'abbreviation')->all())->toBe(['kg' => '1.000000', 'g' => '0.001000']);

    ($this->req)('cashier', 'GET', "{$this->b}/stock/wastage/options")->assertStatus(403);
    ($this->req)('kitchen', 'GET', "{$this->b}/inventory/locations")->assertStatus(403);
    ($this->req)('manager', 'GET', "/branches/{$this->kandy->id}/stock/wastage/options")->assertStatus(403);
});

it('prints combo parts on the receipt and order lines; plain lines have none', function () {
    m5Setup($this);
    ($this->in)(fn () => DB::connection('tenant')->table('user_roles')
        ->where('user_id', DB::connection('tenant')->table('users')->where('email', "manager@{$this->tenant->slug}.test")->value('id'))->update(['branch_id' => null]));
    Cache::flush();
    $cat = ($this->in)(fn () => DB::connection('tenant')->table('menu_items')->where('id', $this->ids['kottuItem'])->value('category_id'));
    $combo = ($this->req)('manager', 'POST', '/menu-items', ['business_id' => $this->biz, 'category_id' => $cat, 'name' => 'Rice & Curry Combo',
        'base_price' => '1800.00', 'kind' => 'combo'])->assertCreated()->json('data');
    ($this->req)('manager', 'PUT', "/menu-items/{$combo['id']}/combo-groups", ['groups' => [
        ['name' => 'Main', 'min_select' => 1, 'max_select' => 1, 'choices' => [['item_variant_id' => $this->ids['kottu'], 'is_default' => true]]],
        ['name' => 'Drink', 'min_select' => 1, 'max_select' => 1, 'choices' => [['item_variant_id' => $this->ids['limeJuice'], 'is_default' => true]]],
    ]])->assertOk();

    [$o, $bill] = ($this->billed)(['order_type' => 'takeaway', 'lines' => [
        ['item_variant_id' => $combo['variants'][0]['id'], 'quantity' => 2], ['item_variant_id' => $this->ids['tea'], 'quantity' => 1]]]);
    $order = ($this->req)('cashier', 'GET', "{$this->b}/orders/{$o['id']}")->assertOk()->json('data');
    $comboLine = collect($order['lines'])->firstWhere('item_variant_id', $combo['variants'][0]['id']);
    expect(collect($comboLine['components'])->pluck('quantity')->all())->toBe(['1', '1']);

    $lines = collect(($this->req)('cashier', 'GET', "{$this->b}/bills/{$bill['id']}/receipt")->assertOk()->json('data.lines'));
    $c = $lines->first(fn ($l) => str_contains($l['description'], 'Combo'));
    expect(collect($c['components'])->map(fn ($x) => [$x['name'], $x['quantity']])->sort()->values()->all())->toBe([['Chicken Kottu', '2'], ['Fresh Lime Juice', '2']])
        ->and(array_keys($c['components'][0]))->toBe(['name', 'variant_name', 'quantity']);
    expect($lines->reject(fn ($l) => $l === $c)->pluck('components')->all())->toBe([[]]);
});
