<?php

use App\Modules\Inventory\StockMovement;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../M7/Setup.php';

/** M11b recipes (docs/m11-spec.md decision 7 + §b): versions, sub-recipes, yield/loss, deduction, refunds, combos, food cost. */
beforeEach(function () {
    m7Setup($this);
    $this->rice = ($this->stockItem)('RICE', 'kg', ['standard_cost' => '200']);
    $this->oil = ($this->stockItem)('OIL', 'l', ['standard_cost' => '800']);
    $this->cola = ($this->stockItem)('COLA', 'bottle', ['standard_cost' => '150']);
    foreach ([$this->rice => '100', $this->oil => '20', $this->cola => '50'] as $id => $q) {
        ($this->opening)($id, $q);
    }
    $this->q = ['branch_id' => $this->main->id];
    $this->recipe = fn (string $menuItem, array $body) => ($this->req)('manager', 'POST', "/menu-items/{$menuItem}/recipes", $this->q + $body)->assertCreated()->json('data');
    $this->activate = fn (string $id) => ($this->req)('manager', 'POST', "/recipes/{$id}/activate", $this->q)->assertOk()->json('data');
});

it('deducts by the active recipe with unit conversion, loss and yield instead of the stock link', function () {
    ($this->link)($this->ids['teaItem'], [$this->cola => '1']);
    // 500 g rice at 20% loss, 0.1 l oil; yield 2 portions → per portion 0.3125 kg rice, 0.05 l oil.
    $r = ($this->recipe)($this->ids['teaItem'], ['yield_quantity' => '2', 'lines' => [
        ['inventory_item_id' => $this->rice, 'quantity' => '500', 'unit_id' => ($this->unitId)('g'), 'loss_percent' => '20'],
        ['inventory_item_id' => $this->oil, 'quantity' => '0.1']]]);
    expect($r['status'])->toBe('draft')->and($r['version'])->toBe(1)->and($r['lines'][0]['base_quantity'])->toBe('0.500');

    // Draft only: the link still applies.
    ($this->paid)([($this->teaLine)(1)]);
    expect(($this->onHand)($this->cola))->toBe('49.000')->and(($this->onHand)($this->rice))->toBe('100.000');

    ($this->activate)($r['id']);
    [$o] = ($this->paid)([($this->teaLine)(4)]);
    expect(($this->onHand)($this->rice))->toBe('98.750')->and(($this->onHand)($this->oil))->toBe('19.800')
        ->and(($this->onHand)($this->cola))->toBe('49.000')
        ->and(($this->ledgerSum)($this->rice))->toBe('98.750');
    $m = ($this->in)(fn () => StockMovement::query()->where('reference_id', $o['id'])->pluck('quantity', 'inventory_item_id')->all());
    expect($m)->toHaveCount(2);
});

it('prefers a variant recipe over the all-variant one, and versions archive the previous active', function () {
    $all = ($this->recipe)($this->ids['teaItem'], ['lines' => [['inventory_item_id' => $this->cola, 'quantity' => '1']]]);
    ($this->activate)($all['id']);
    $v = ($this->recipe)($this->ids['teaItem'], ['item_variant_id' => $this->ids['tea'], 'lines' => [['inventory_item_id' => $this->cola, 'quantity' => '2']]]);
    ($this->activate)($v['id']);
    ($this->paid)([($this->teaLine)(1)]);
    expect(($this->onHand)($this->cola))->toBe('48.000');

    // New version of the variant recipe; one draft at a time; only drafts edit.
    $v2 = ($this->recipe)($this->ids['teaItem'], ['item_variant_id' => $this->ids['tea'], 'lines' => [['inventory_item_id' => $this->cola, 'quantity' => '3']]]);
    expect($v2['version'])->toBe(2)->and($v2['family_id'])->toBe($v['family_id']);
    ($this->req)('manager', 'POST', "/menu-items/{$this->ids['teaItem']}/recipes", $this->q + ['item_variant_id' => $this->ids['tea'], 'lines' => []])
        ->assertStatus(409)->assertJsonPath('error.code', 'recipe_draft_exists');
    ($this->req)('manager', 'PUT', "/recipes/{$v['id']}", $this->q + ['yield_quantity' => '2'])->assertStatus(409)->assertJsonPath('error.code', 'recipe_not_editable');
    ($this->req)('manager', 'PUT', "/recipes/{$v2['id']}", $this->q + ['lines' => [['inventory_item_id' => $this->cola, 'quantity' => '1.5']]])->assertOk();
    ($this->activate)($v2['id']);
    $list = collect(($this->req)('manager', 'GET', "/menu-items/{$this->ids['teaItem']}/recipes?branch_id={$this->main->id}")->assertOk()->json('data'));
    expect($list)->toHaveCount(3)->and($list->where('status', 'active')->pluck('id')->sort()->values()->all())->toBe(collect([$all['id'], $v2['id']])->sort()->values()->all());
    expect(($this->in)(fn () => DB::connection('tenant')->table('recipes')->where('id', $v['id'])->value('status')))->toBe('archived');
    ($this->paid)([($this->teaLine)(2)]);
    expect(($this->onHand)($this->cola))->toBe('45.000');
    expect(($this->in)(fn () => DB::connection('tenant')->table('audit_logs')->where('action', 'recipe.activated')->count()))->toBe(3);
});

it('expands prep sub-recipes, refuses loops, and costs portions with margin', function () {
    // Prep: fried rice base, 2 kg rice + 0.2 l oil, yields 10 portions → cost (400 + 160) / 10 = 56.
    $prep = ($this->req)('manager', 'POST', '/recipes', $this->q + ['name' => 'Fried rice base', 'yield_quantity' => '10', 'lines' => [
        ['inventory_item_id' => $this->rice, 'quantity' => '2'], ['inventory_item_id' => $this->oil, 'quantity' => '0.2']]])->assertCreated()->json('data');
    ($this->activate)($prep['id']);
    $r = ($this->recipe)($this->ids['teaItem'], ['lines' => [['sub_family_id' => $prep['family_id'], 'quantity' => '1'],
        ['inventory_item_id' => $this->cola, 'quantity' => '1']]]);
    ($this->activate)($r['id']);

    $c = ($this->req)('manager', 'GET', "/recipes/{$r['id']}/cost?branch_id={$this->main->id}")->assertOk()->json('data');
    expect($c['cost_per_portion'])->toBe('206.0000')->and($c['missing_costs'])->toBe([]);
    $price = $c['prices'][0]['price'];
    expect($c['prices'][0]['gross_profit'])->toBe(number_format((float) $price - 206, 2, '.', ''));
    $fc = ($this->req)('manager', 'GET', "{$this->b}/food-cost")->assertOk()->json('data');
    expect($fc)->toHaveCount(1)->and($fc[0]['cost_per_portion'])->toBe('206.0000');

    ($this->paid)([($this->teaLine)(5)]);
    expect(($this->onHand)($this->rice))->toBe('99.000')->and(($this->onHand)($this->oil))->toBe('19.900')->and(($this->onHand)($this->cola))->toBe('45.000');

    // Prep B uses A; a new version of A using B is a loop.
    $b = ($this->req)('manager', 'POST', '/recipes', $this->q + ['name' => 'B', 'lines' => [['sub_family_id' => $prep['family_id'], 'quantity' => '1']]])->assertCreated()->json('data');
    ($this->activate)($b['id']);
    $a2 = ($this->req)('manager', 'POST', '/recipes', $this->q + ['family_id' => $prep['family_id'], 'lines' => [['sub_family_id' => $b['family_id'], 'quantity' => '1']]])
        ->assertCreated()->json('data');
    expect($a2['name'])->toBe('Fried rice base')->and($a2['version'])->toBe(2);
    ($this->req)('manager', 'POST', "/recipes/{$a2['id']}/activate", $this->q)->assertStatus(422)->assertJsonPath('error.code', 'recipe_cycle');
    ($this->req)('manager', 'POST', '/recipes', $this->q + ['name' => 'X', 'lines' => [['sub_family_id' => $r['family_id'], 'quantity' => '1']]])
        ->assertStatus(422)->assertJsonPath('error.code', 'sub_recipe_not_found');
});

it('restocks a refund by the recipe the sale used, capped by what was deducted', function () {
    $r = ($this->recipe)($this->ids['teaItem'], ['lines' => [['inventory_item_id' => $this->rice, 'quantity' => '0.25']]]);
    ($this->activate)($r['id']);
    [$o, $bill] = ($this->paid)([($this->teaLine)(4)]);
    expect(($this->onHand)($this->rice))->toBe('99.000');
    ($this->req)('manager', 'POST', "{$this->b}/orders/{$o['id']}/refunds", ['method' => 'cash', 'reason' => 'Unopened',
        'lines' => [['bill_line_id' => $bill['lines'][0]['id'], 'quantity' => 2, 'restock' => true]]])->assertCreated();
    expect(($this->onHand)($this->rice))->toBe('99.500')->and(($this->ledgerSum)($this->rice))->toBe('99.500');
});

it('deducts combo parts by their own recipes or links, plus the combo item itself', function () {
    ($this->in)(fn () => DB::connection('tenant')->table('user_roles')
        ->where('user_id', DB::connection('tenant')->table('users')->where('email', "manager@{$this->tenant->slug}.test")->value('id'))->update(['branch_id' => null]));
    Cache::flush();
    $cat = ($this->in)(fn () => DB::connection('tenant')->table('menu_items')->where('id', $this->ids['teaItem'])->value('category_id'));
    $combo = ($this->req)('manager', 'POST', '/menu-items', ['business_id' => $this->biz, 'category_id' => $cat, 'name' => 'Tea Combo',
        'base_price' => '900.00', 'kind' => 'combo'])->assertCreated()->json('data');
    ($this->req)('manager', 'PUT', "/menu-items/{$combo['id']}/combo-groups", ['groups' => [
        ['name' => 'Drink', 'min_select' => 1, 'max_select' => 1, 'choices' => [['item_variant_id' => $this->ids['tea'], 'is_default' => true]]],
        ['name' => 'Main', 'min_select' => 1, 'max_select' => 1, 'choices' => [['item_variant_id' => $this->ids['kottu'], 'is_default' => true]]],
    ]])->assertOk();
    $r = ($this->recipe)($this->ids['teaItem'], ['lines' => [['inventory_item_id' => $this->rice, 'quantity' => '0.1']]]);
    ($this->activate)($r['id']);
    ($this->link)($this->ids['kottuItem'], [$this->oil => '0.05']);
    ($this->link)($combo['id'], [$this->cola => '1']);

    ($this->paid)([['item_variant_id' => $combo['variants'][0]['id'], 'quantity' => 3]]);
    expect(($this->onHand)($this->rice))->toBe('99.700')->and(($this->onHand)($this->oil))->toBe('19.850')->and(($this->onHand)($this->cola))->toBe('47.000');
});

it('converts links to a draft recipe, refuses empty activation, and keeps recipes to inventory permissions and the business', function () {
    ($this->link)($this->ids['teaItem'], [$this->cola => '2']);
    $d = ($this->req)('manager', 'POST', "/menu-items/{$this->ids['teaItem']}/recipes/from-links", $this->q)->assertCreated()->json('data');
    expect($d['lines'][0]['inventory_item_id'])->toBe($this->cola)->and($d['lines'][0]['quantity'])->toBe('2.000');
    ($this->req)('manager', 'PUT', "/recipes/{$d['id']}", $this->q + ['lines' => []])->assertOk();
    ($this->req)('manager', 'POST', "/recipes/{$d['id']}/activate", $this->q)->assertStatus(422)->assertJsonPath('error.code', 'recipe_empty');
    ($this->req)('manager', 'PUT', "/recipes/{$d['id']}", $this->q + ['lines' => [['inventory_item_id' => $this->cola, 'quantity' => '1', 'unit_id' => ($this->unitId)('kg')]]])
        ->assertStatus(422)->assertJsonPath('error.code', 'unit_not_allowed');

    foreach (['cashier', 'kitchen'] as $who) {
        ($this->req)($who, 'GET', "/recipes/{$d['id']}?branch_id={$this->main->id}")->assertStatus(403);
        ($this->req)($who, 'GET', "{$this->b}/food-cost")->assertStatus(403);
    }
    ($this->req)('manager', 'GET', "/branches/{$this->kandy->id}/food-cost")->assertStatus(403);
    ($this->req)('manager', 'GET', '/recipes/'.Str::uuid()."?branch_id={$this->main->id}")->assertStatus(404);
});
