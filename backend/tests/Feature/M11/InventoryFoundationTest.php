<?php

use App\Core\Tenant\TenantProvisioner;
use App\Modules\Inventory\InventoryService;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../M7/Setup.php';

/** M11a inventory foundation (docs/m11-spec.md §a): stores, units, wastage, counts, approval, reorder, scope. */
beforeEach(function () {
    m7Setup($this);
    $this->db = fn () => DB::connection('tenant');
    $this->cola = ($this->stockItem)('COLA');
    $this->rice = ($this->stockItem)('RICE', 'kg', ['standard_cost' => '200']);
    $this->mainStore = ($this->in)(fn () => InventoryService::defaultLocationId($this->biz, $this->main->id));
    $this->count = fn (string $path, array $body = [], string $who = 'manager') => ($this->req)($who, 'POST', "{$this->b}/stock/counts{$path}", $body);
    $this->audits = fn (string $action) => ($this->in)(fn () => ($this->db)()->table('audit_logs')->where('action', $action)->count());
});

it('backfills a default store per branch and keeps balances equal to the sum of movements', function () {
    ($this->opening)($this->cola, '24');
    ($this->link)($this->ids['teaItem'], [$this->cola => '1']);
    ($this->paid)([($this->teaLine)(3)]);
    $provisioner = app(TenantProvisioner::class);
    $admin = fn (Closure $fn) => (fn ($db) => $this->asAdmin($db, $fn))->call($provisioner, $this->tenant->database()->firstOrFail());
    $admin(function (Connection $a) {
        expect(Artisan::call('migrate:rollback', ['--database' => 'tenant_admin', '--path' => 'database/migrations/tenant', '--step' => 12, '--force' => true]))->toBe(0); // M14b, M14a, M13c, M13b, M13a, M12c, M12b, M12a, M11d, M11c, M11b, then M11a
        expect($a->getSchemaBuilder()->hasTable('recipes'))->toBeFalse()
            ->and($a->getSchemaBuilder()->hasColumn('stock_movements', 'location_id'))->toBeFalse();
    });
    $provisioner->migrate($this->tenant);

    ($this->in)(function () {
        $db = ($this->db)();
        expect($db->table('inventory_locations')->where('is_default', true)->count())->toBe($db->table('branches')->count())
            ->and($db->table('stock_movements')->whereNull('location_id')->count())->toBe(0);
        $store = $db->table('inventory_locations')->where('branch_id', $this->main->id)->where('is_default', true)->value('id');
        foreach ($db->table('stock_balances')->get() as $bal) {
            expect($bal->location_id)->toBe($db->table('inventory_locations')->where('branch_id', $bal->branch_id)->where('is_default', true)->value('id'))
                ->and(InventoryService::qty($bal->quantity_on_hand)->isEqualTo(InventoryService::qty($db->table('stock_movements')
                    ->where('inventory_item_id', $bal->inventory_item_id)->where('location_id', $bal->location_id)->sum('quantity'))))->toBeTrue();
        }
        expect($db->table('unit_conversions')->count())->toBe(4)->and($store)->not->toBeNull();
    });
    expect(($this->onHand)($this->cola))->toBe('21.000');
});

it('manages stores: one default, unique names, cannot deactivate with stock or the default', function () {
    $u = "{$this->b}/inventory/locations";
    $list = ($this->req)('manager', 'GET', $u)->assertOk()->json('data');
    expect($list)->toHaveCount(1)->and($list[0]['is_default'])->toBeTrue();
    $bar = ($this->req)('manager', 'POST', $u, ['name' => 'Bar store'])->assertCreated()->json('data.id');
    ($this->req)('manager', 'POST', $u, ['name' => 'bar STORE'])->assertStatus(409)->assertJsonPath('error.code', 'location_name_taken');
    ($this->req)('manager', 'PATCH', "$u/{$this->mainStore}", ['status' => 'inactive'])->assertStatus(409)->assertJsonPath('error.code', 'location_is_default');

    ($this->req)('manager', 'POST', "{$this->b}/stock/opening", ['location_id' => $bar, 'reason' => 'Opening', 'items' => [['inventory_item_id' => $this->cola, 'quantity_after' => '5']]])->assertCreated();
    expect(($this->req)('manager', 'GET', '/inventory/items', ['branch_id' => $this->main->id, 'location_id' => $bar])->json('data.0.on_hand'))->toBe('5.000')
        ->and(($this->onHand)($this->cola))->toBe('5.000');
    expect(($this->req)('manager', 'GET', '/inventory/items', ['branch_id' => $this->main->id])->json('data.0.on_hand'))->toBe('0.000');
    ($this->req)('manager', 'PATCH', "$u/$bar", ['status' => 'inactive'])->assertStatus(409)->assertJsonPath('error.code', 'location_has_stock');

    ($this->req)('manager', 'PATCH', "$u/$bar", ['is_default' => true])->assertOk()->assertJsonPath('data.is_default', true);
    expect(($this->in)(fn () => ($this->db)()->table('inventory_locations')->where('branch_id', $this->main->id)->where('is_default', true)->pluck('id')->all()))->toBe([$bar]);
    ($this->req)('manager', 'PATCH', "$u/{$this->mainStore}", ['status' => 'inactive'])->assertOk();
    ($this->req)('manager', 'GET', '/inventory/items', ['branch_id' => $this->main->id, 'location_id' => $this->mainStore])->assertStatus(422)->assertJsonPath('error.code', 'location_not_found');
    ($this->req)('manager', 'GET', "/branches/{$this->kandy->id}/inventory/locations")->assertStatus(403);
    ($this->req)('manager', 'GET', '/inventory/items', ['branch_id' => $this->main->id, 'location_id' => ($this->in)(fn () => InventoryService::defaultLocationId($this->biz, $this->kandy->id))])->assertStatus(422);
});

it('converts entry units to the base unit at scale 3 HALF_UP and refuses units not set up', function () {
    ($this->req)('manager', 'PUT', "/inventory/items/{$this->cola}/units", ['branch_id' => $this->main->id, 'units' => [['unit_id' => ($this->unitId)('pack'), 'factor_to_base' => '6']]])
        ->assertOk()->assertJsonPath('data.units.0.factor_to_base', '6.000000');
    ($this->req)('manager', 'PUT', "/inventory/items/{$this->cola}/units", ['branch_id' => $this->main->id, 'units' => [['unit_id' => ($this->unitId)('bottle'), 'factor_to_base' => '2']]])
        ->assertStatus(422)->assertJsonPath('error.code', 'unit_not_allowed');
    $units = ($this->req)('manager', 'GET', "/inventory/items/{$this->rice}/units", ['branch_id' => $this->main->id])->json('data');
    expect(collect($units['conversions'])->pluck('abbreviation')->all())->toBe(['g']);

    $waste = fn (string $item, string $q, string $unit) => ($this->req)('manager', 'POST', "{$this->b}/stock/wastage",
        ['reason' => 'spoiled', 'items' => [['inventory_item_id' => $item, 'quantity' => $q, 'unit_id' => ($this->unitId)($unit)]]]);
    expect($waste($this->rice, '1234.5', 'g')->assertCreated()->json('data.items.0.base_quantity'))->toBe('1.235'); // 1.2345 → 1.235
    expect($waste($this->rice, '0.4', 'g')->assertStatus(422)->json('error.code'))->toBe('quantity_invalid'); // 0.0004 kg rounds to 0
    expect($waste($this->cola, '2', 'pack')->assertCreated()->json('data.items.0.base_quantity'))->toBe('12.000');
    expect($waste($this->cola, '1', 'ml')->assertStatus(422)->json('error.code'))->toBe('unit_not_allowed');
    expect(($this->onHand)($this->rice))->toBe('-1.235')->and(($this->onHand)($this->cola))->toBe('-12.000');
});

it('records wastage as a numbered negative movement with an audit row; kitchen may, cashier may not', function () {
    ($this->opening)($this->rice, '10');
    $u = "{$this->b}/stock/wastage";
    ($this->req)('manager', 'POST', $u, ['reason' => 'other', 'items' => [['inventory_item_id' => $this->rice, 'quantity' => '1']]])
        ->assertStatus(422)->assertJsonPath('error.code', 'reason_required');
    ($this->req)('manager', 'POST', $u, ['reason' => 'melted', 'items' => [['inventory_item_id' => $this->rice, 'quantity' => '1']]])->assertStatus(422);
    $w = ($this->req)('kitchen', 'POST', $u, ['reason' => 'dropped', 'note' => 'Tray fell', 'items' => [['inventory_item_id' => $this->rice, 'quantity' => '0.75']]],
        ['Idempotency-Key' => $key = (string) Str::uuid()])->assertCreated()->json('data');
    expect($w['wastage_number'])->toBe('WST-000001')->and($w['location_id'])->toBe($this->mainStore);
    ($this->req)('kitchen', 'POST', $u, ['reason' => 'dropped', 'note' => 'Tray fell', 'items' => [['inventory_item_id' => $this->rice, 'quantity' => '0.75']]], ['Idempotency-Key' => $key])->assertCreated();
    ($this->req)('manager', 'POST', $u, ['reason' => 'other', 'note' => 'Rats', 'items' => [['inventory_item_id' => $this->rice, 'quantity' => '0.25']]])->assertCreated();
    expect(($this->onHand)($this->rice))->toBe('9.000')->and(($this->audits)('inventory.wastage'))->toBe(2);
    $moves = ($this->req)('manager', 'GET', "{$this->b}/stock/movements", ['type' => 'wastage'])->json('data');
    expect(collect($moves)->pluck('quantity')->all())->toBe(['-0.250', '-0.750'])->and($moves[0]['reference_type'])->toBe('wastage');
    expect(($this->req)('kitchen', 'GET', $u)->assertOk()->json('data'))->toHaveCount(2);
    ($this->req)('cashier', 'POST', $u, ['reason' => 'dropped', 'items' => [['inventory_item_id' => $this->rice, 'quantity' => '1']]])->assertStatus(403);
    ($this->req)('kitchen', 'GET', "{$this->b}/stock/movements")->assertStatus(403);
    ($this->req)('manager', 'POST', "/branches/{$this->kandy->id}/stock/wastage", ['reason' => 'dropped', 'items' => [['inventory_item_id' => $this->rice, 'quantity' => '1']]])->assertStatus(403);
    expect(fn () => ($this->in)(fn () => ($this->db)()->table('wastage_records')->update(['note' => 'x'])))->toThrow(Exception::class);
});

it('posts count variance against the start snapshot so sales between start and post are not variance', function () {
    ($this->link)($this->ids['teaItem'], [$this->cola => '1']);
    ($this->opening)($this->cola, '20');
    $c = ($this->count)('', ['item_ids' => [$this->cola]])->assertCreated()->json('data');
    expect($c['count_number'])->toBe('CNT-000001')->and($c['lines'][0]['system_qty'])->toBe('20.000');

    ($this->paid)([($this->teaLine)(3)]); // sold after the count started: on hand 17
    expect(($this->onHand)($this->cola))->toBe('17.000');
    ($this->req)('manager', 'PUT', "{$this->b}/stock/counts/{$c['id']}/lines", ['lines' => [['inventory_item_id' => $this->rice, 'counted_quantity' => '1']]])
        ->assertStatus(422)->assertJsonPath('error.code', 'item_not_in_count');
    $saved = ($this->req)('manager', 'PUT', "{$this->b}/stock/counts/{$c['id']}/lines", ['lines' => [['inventory_item_id' => $this->cola, 'counted_quantity' => '18']]])
        ->assertOk()->json('data.lines.0');
    expect($saved['variance'])->toBe('-2.000');
    ($this->count)("/{$c['id']}/post")->assertStatus(409)->assertJsonPath('error.code', 'count_not_editable');
    ($this->count)("/{$c['id']}/submit")->assertOk()->assertJsonPath('data.status', 'submitted');
    ($this->req)('manager', 'PUT', "{$this->b}/stock/counts/{$c['id']}/lines", ['lines' => [['inventory_item_id' => $this->cola, 'counted_quantity' => '1']]])
        ->assertStatus(409)->assertJsonPath('error.code', 'count_not_editable');
    ($this->count)("/{$c['id']}/post")->assertOk()->assertJsonPath('data.status', 'posted');

    expect(($this->onHand)($this->cola))->toBe('15.000')->and(($this->ledgerSum)($this->cola))->toBe('15.000');
    $m = ($this->req)('manager', 'GET', "{$this->b}/stock/movements", ['type' => 'count_variance'])->json('data');
    expect($m)->toHaveCount(1)->and($m[0]['quantity'])->toBe('-2.000')->and($m[0]['reference_id'])->toBe($c['id']);
    ($this->count)("/{$c['id']}/post")->assertStatus(409);
    ($this->count)("/{$c['id']}/cancel")->assertStatus(409);
    expect(($this->audits)('inventory.count_posted'))->toBe(1);

    $d = ($this->count)('', ['item_ids' => [$this->cola]])->json('data.id');
    ($this->count)("/$d/submit")->assertStatus(422)->assertJsonPath('error.code', 'count_empty');
    ($this->count)("/$d/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
    expect(($this->onHand)($this->cola))->toBe('15.000');
});

it('needs inventory.count.approve to post when the variance value is above the branch threshold', function () {
    ($this->opening)($this->rice, '10'); // standard cost 200 / kg
    ($this->in)(fn () => ($this->db)()->table('role_permissions')
        ->whereIn('role_id', ($this->db)()->table('roles')->where('name', 'Manager')->select('id'))
        ->whereIn('permission_id', ($this->db)()->table('permissions')->where('permission_code', 'inventory.count.approve')->select('id'))->delete());
    ($this->req)('owner', 'PATCH', "/branches/{$this->main->id}", ['count_approval_threshold' => '500'])->assertOk();

    $run = function (string $counted) {
        $c = ($this->count)('', ['item_ids' => [$this->rice]])->json('data.id');
        ($this->req)('manager', 'PUT', "{$this->b}/stock/counts/$c/lines", ['lines' => [['inventory_item_id' => $this->rice, 'counted_quantity' => $counted]]])->assertOk();
        ($this->count)("/$c/submit")->assertOk();

        return $c;
    };
    $small = $run('8'); // 2 kg × 200 = 400 ≤ 500
    ($this->count)("/$small/post")->assertOk()->assertJsonPath('data.variance_value', '400.00');
    $big = $run('11'); // system 8, +3 kg = 600 > 500
    ($this->count)("/$big/post")->assertStatus(403)->assertJsonPath('error.code', 'count_approval_required');
    expect(($this->onHand)($this->rice))->toBe('8.000');
    ($this->count)("/$big/post", [], 'owner')->assertOk();
    expect(($this->onHand)($this->rice))->toBe('11.000');
});

it('suggests reorder quantities from reorder_quantity or level × 2 − on hand', function () {
    ($this->opening)($this->cola, '3');
    ($this->opening)($this->rice, '1.5');
    ($this->req)('manager', 'PUT', "/inventory/items/{$this->cola}/branches/{$this->main->id}", ['reorder_level' => '5', 'reorder_quantity' => '24'])->assertOk();
    ($this->req)('manager', 'PUT', "/inventory/items/{$this->rice}/branches/{$this->main->id}", ['reorder_level' => '2'])->assertOk();
    $s = collect(($this->req)('manager', 'GET', "{$this->b}/stock/reorder-suggestions")->assertOk()->json('data'))->keyBy('item_code');
    expect($s->keys()->sort()->values()->all())->toBe(['COLA', 'RICE'])
        ->and($s['COLA']['suggested_quantity'])->toBe('24.000')->and($s['RICE']['suggested_quantity'])->toBe('2.500');
    ($this->req)('manager', 'PUT', "/inventory/items/{$this->rice}/branches/{$this->main->id}", ['reorder_level' => '1'])->assertOk();
    expect(collect(($this->req)('manager', 'GET', "{$this->b}/stock/reorder-suggestions")->json('data'))->pluck('item_code')->all())->toBe(['COLA']);
    ($this->req)('cashier', 'GET', "{$this->b}/stock/reorder-suggestions")->assertStatus(403);
    ($this->req)('manager', 'GET', "/branches/{$this->kandy->id}/stock/reorder-suggestions")->assertStatus(403);
});

it('stores item type and standard cost, filters by type, and keeps permissions per endpoint', function () {
    $pack = ($this->stockItem)('BOX', 'pcs', ['item_type' => 'packaging', 'standard_cost' => '12.5']);
    ($this->req)('manager', 'POST', '/inventory/items', ['branch_id' => $this->main->id, 'item_code' => 'BAD', 'name' => 'Bad', 'base_unit_id' => ($this->unitId)('pcs'), 'item_type' => 'tool'])->assertStatus(422);
    $rows = ($this->req)('manager', 'GET', '/inventory/items', ['branch_id' => $this->main->id, 'item_type' => 'packaging'])->json('data');
    expect($rows)->toHaveCount(1)->and($rows[0]['id'])->toBe($pack)->and($rows[0]['standard_cost'])->toBe('12.5000')->and($rows[0]['item_type'])->toBe('packaging');

    $c = ($this->count)('', ['item_ids' => [$this->cola]])->json('data.id');
    foreach (['GET' => ["{$this->b}/stock/counts", "{$this->b}/stock/counts/$c", "{$this->b}/inventory/locations", "{$this->b}/stock/wastage"],
        'POST' => ["{$this->b}/stock/counts", "{$this->b}/stock/counts/$c/submit", "{$this->b}/stock/counts/$c/post", "{$this->b}/inventory/locations"]] as $method => $uris) {
        foreach ($uris as $uri) {
            ($this->req)('cashier', $method, $uri, ['name' => 'X'])->assertStatus(403);
        }
    }
    ($this->req)('kitchen', 'POST', "{$this->b}/stock/counts", [])->assertStatus(403);
    ($this->req)('kandy.manager', 'GET', "{$this->b}/stock/counts/$c")->assertStatus(403);
    ($this->req)('kandy.manager', 'POST', "/branches/{$this->kandy->id}/stock/counts/$c/post")->assertStatus(404);
});
