<?php

use App\Core\Tenant\TenantManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/Setup.php';

/** M7 inventory API: items, adjustments, opening, low stock, permissions and scope (docs/m7-spec.md). */
beforeEach(function () {
    m7Setup($this);
    $this->cola = ($this->stockItem)('COLA');
});

it('creates items with a business-unique code and validates units', function () {
    ($this->req)('manager', 'POST', '/inventory/items', ['branch_id' => $this->main->id, 'item_code' => 'COLA', 'name' => 'Dup', 'base_unit_id' => ($this->unitId)('pcs')])
        ->assertStatus(409)->assertJsonPath('error.code', 'item_code_taken');
    ($this->req)('manager', 'POST', '/inventory/items', ['branch_id' => $this->main->id, 'item_code' => 'X1', 'name' => 'X', 'base_unit_id' => (string) Str::uuid()])
        ->assertStatus(422)->assertJsonPath('error.code', 'unit_not_found');
    ($this->req)('manager', 'POST', '/inventory/units', ['branch_id' => $this->main->id, 'name' => 'Crate', 'abbreviation' => 'crt', 'unit_type' => 'count'])->assertCreated();
    ($this->req)('manager', 'POST', '/inventory/categories', ['branch_id' => $this->main->id, 'name' => 'Drinks'])->assertCreated();
    expect(($this->req)('manager', 'GET', '/inventory/units', ['branch_id' => $this->main->id])->json('data'))->toHaveCount(8);
});

it('posts adjustments by quantity_after and delta with a signed movement, a number and an audit row', function () {
    ($this->opening)($this->cola, '10');
    ($this->req)('manager', 'POST', "{$this->b}/stock/opening", ['reason' => 'Again', 'items' => [['inventory_item_id' => $this->cola, 'quantity_after' => '5']]])
        ->assertStatus(422)->assertJsonPath('error.code', 'opening_not_allowed');

    $a = ($this->req)('manager', 'POST', "{$this->b}/stock/adjustments", ['reason' => 'Broken bottles', 'items' => [['inventory_item_id' => $this->cola, 'delta' => '-2.5']]])
        ->assertCreated()->json('data');
    expect($a['adjustment_number'])->toBe('ADJ-000002')->and($a['items'][0]['quantity_before'])->toBe('10.000')->and($a['items'][0]['quantity_after'])->toBe('7.500');
    ($this->req)('manager', 'POST', "{$this->b}/stock/adjustments", ['reason' => 'Count', 'items' => [['inventory_item_id' => $this->cola, 'quantity_after' => '12']]])->assertCreated();
    expect(($this->onHand)($this->cola))->toBe('12.000')->and(($this->ledgerSum)($this->cola))->toBe('12.000');
    $types = collect(($this->req)('manager', 'GET', "{$this->b}/stock/movements", ['type' => 'adjustment'])->json('data'))->pluck('quantity')->all();
    expect($types)->toBe(['4.500', '-2.500'])
        ->and(($this->in)(fn () => DB::connection('tenant')->table('audit_logs')->where('action', 'inventory.adjusted')->count()))->toBe(2);
});

it('refuses adjustments without a reason, with no change, with both fields, over 100 items, or on an inactive item', function () {
    $u = "{$this->b}/stock/adjustments";
    ($this->req)('manager', 'POST', $u, ['items' => [['inventory_item_id' => $this->cola, 'delta' => '1']]])->assertStatus(422);
    ($this->req)('manager', 'POST', $u, ['reason' => 'ab', 'items' => [['inventory_item_id' => $this->cola, 'delta' => '1']]])->assertStatus(422);
    ($this->req)('manager', 'POST', $u, ['reason' => 'Count', 'items' => [['inventory_item_id' => $this->cola, 'delta' => '0']]])->assertStatus(422)->assertJsonPath('error.code', 'quantity_invalid');
    ($this->req)('manager', 'POST', $u, ['reason' => 'Count', 'items' => [['inventory_item_id' => $this->cola, 'delta' => '1', 'quantity_after' => '3']]])->assertStatus(422);
    $many = array_map(fn () => ['inventory_item_id' => (string) Str::uuid(), 'delta' => '1'], range(1, 101));
    ($this->req)('manager', 'POST', $u, ['reason' => 'Count', 'items' => $many])->assertStatus(422);
    ($this->req)('manager', 'PUT', "/inventory/items/{$this->cola}", ['branch_id' => $this->main->id, 'status' => 'inactive'])->assertOk();
    ($this->req)('manager', 'POST', $u, ['reason' => 'Count', 'items' => [['inventory_item_id' => $this->cola, 'delta' => '1']]])->assertStatus(422)->assertJsonPath('error.code', 'item_inactive');
    expect(($this->in)(fn () => DB::connection('tenant')->table('stock_adjustments')->count()))->toBe(0);
});

it('replays an adjustment with the same Idempotency-Key', function () {
    $key = ['Idempotency-Key' => (string) Str::uuid()];
    $body = ['reason' => 'Count', 'items' => [['inventory_item_id' => $this->cola, 'delta' => '3']]];
    $a = ($this->req)('manager', 'POST', "{$this->b}/stock/adjustments", $body, $key)->assertCreated()->json('data.id');
    expect(($this->req)('manager', 'POST', "{$this->b}/stock/adjustments", $body, $key)->json('data.id'))->toBe($a);
    expect(($this->onHand)($this->cola))->toBe('3.000');
});

it('lists low stock by branch reorder_level over minimum_stock and reflects threshold changes at once', function () {
    $rice = ($this->stockItem)('RICE', 'kg', ['minimum_stock' => '5']);
    ($this->opening)($this->cola, '9');
    ($this->opening)($rice, '4');
    $low = fn () => collect(($this->req)('manager', 'GET', "{$this->b}/stock/low")->assertOk()->json('data'))->pluck('item_code')->sort()->values()->all();
    expect($low())->toBe(['RICE']);

    ($this->req)('manager', 'PUT', "/inventory/items/{$this->cola}/branches/{$this->main->id}", ['reorder_level' => '10'])->assertOk()->assertJsonPath('data.is_low', true);
    ($this->req)('manager', 'PUT', "/inventory/items/{$rice}/branches/{$this->main->id}", ['reorder_level' => '4'])->assertOk();
    expect($low())->toBe(['COLA', 'RICE'])
        ->and(($this->req)('manager', 'GET', "{$this->b}/stock/summary")->json('data.low_stock_count'))->toBe(2)
        ->and(($this->req)('manager', 'GET', '/inventory/items', ['branch_id' => $this->main->id, 'low' => 1])->json('data'))->toHaveCount(2);
    ($this->req)('manager', 'PUT', "/inventory/items/{$rice}/branches/{$this->main->id}", ['reorder_level' => '3'])->assertOk();
    expect($low())->toBe(['COLA']);
});

it('replaces menu stock links, audited, and refuses links to another business or a zero quantity', function () {
    ($this->link)($this->ids['teaItem'], [$this->cola => '1']);
    ($this->link)($this->ids['teaItem'], [$this->cola => '2']);
    expect(($this->req)('manager', 'GET', "/menu-items/{$this->ids['teaItem']}/stock-links", ['branch_id' => $this->main->id])->json('data.0.quantity_per_sale'))->toBe('2.000');
    ($this->req)('manager', 'PUT', "/menu-items/{$this->ids['teaItem']}/stock-links", ['branch_id' => $this->main->id, 'links' => [['inventory_item_id' => (string) Str::uuid(), 'quantity_per_sale' => 1]]])
        ->assertStatus(422)->assertJsonPath('error.code', 'link_unit_invalid');
    ($this->req)('manager', 'PUT', "/menu-items/{$this->ids['teaItem']}/stock-links", ['branch_id' => $this->main->id, 'links' => [['inventory_item_id' => $this->cola, 'quantity_per_sale' => 0]]])
        ->assertStatus(422);
    expect(($this->in)(fn () => DB::connection('tenant')->table('audit_logs')->where('action', 'inventory.links_set')->count()))->toBe(2);
});

it('gives cashiers and kitchen 403 on every inventory endpoint', function () {
    $m = $this->main->id;
    $calls = [['GET', '/inventory/items?branch_id='.$m], ['GET', '/inventory/units?branch_id='.$m], ['POST', '/inventory/items'], ['PUT', "/inventory/items/{$this->cola}"],
        ['PUT', "/inventory/items/{$this->cola}/branches/{$m}"], ['PUT', "/menu-items/{$this->ids['teaItem']}/stock-links"], ['POST', "/branches/{$m}/stock/adjustments"],
        ['POST', "/branches/{$m}/stock/opening"], ['GET', "/branches/{$m}/stock/movements"], ['GET', "/branches/{$m}/stock/low"], ['GET', "/branches/{$m}/stock/summary"]];
    foreach (['cashier', 'kitchen'] as $who) {
        foreach ($calls as [$method, $uri]) {
            ($this->req)($who, $method, $uri, ['branch_id' => $m])->assertForbidden();
        }
    }
});

it('keeps a manager of one branch out of another branch', function () {
    $k = $this->kandy->id;
    ($this->req)('manager', 'GET', "/branches/{$k}/stock/low")->assertForbidden();
    ($this->req)('manager', 'POST', "/branches/{$k}/stock/adjustments", ['reason' => 'Count', 'items' => [['inventory_item_id' => $this->cola, 'delta' => '1']]])->assertForbidden();
    ($this->req)('manager', 'GET', '/inventory/items', ['branch_id' => $k])->assertForbidden();
    ($this->req)('kandy.manager', 'GET', '/inventory/items', ['branch_id' => $k])->assertOk();
    ($this->req)('kandy.manager', 'GET', "{$this->b}/stock/movements")->assertForbidden();
});

it('returns 403 module_not_licensed when the inventory module is not in the plan', function () {
    $control = DB::connection('control');
    $module = $control->table('platform_modules')->where('code', 'inventory')->value('id');
    $control->table('platform_modules')->where('id', $module)->update(['status' => 'inactive']);
    try {
        ($this->req)('manager', 'GET', '/inventory/items', ['branch_id' => $this->main->id])->assertForbidden()->assertJsonPath('error.code', 'module_not_licensed');
        ($this->req)('manager', 'GET', "{$this->b}/orders")->assertOk();
    } finally {
        $control->table('platform_modules')->where('id', $module)->update(['status' => 'active']);
    }
});

it('isolates stock between tenants', function () {
    $other = $this->newTenant('Other Cafe');
    expect(app(TenantManager::class)->run($other, fn () => DB::connection('tenant')->table('inventory_items')->count()))->toBe(0);
    ($this->req)('manager', 'PUT', "/inventory/items/{$this->cola}", ['branch_id' => $this->main->id, 'name' => 'Cola 500ml'])->assertOk();
    app('auth')->forgetGuards();
    expect(($this->json('GET', '/api/v1/inventory/items?branch_id='.$this->main->id, [], ['X-Tenant' => $other->slug, 'Authorization' => 'Bearer '.$this->tokens['manager']]))->status())->toBeIn([401, 403]);
});
