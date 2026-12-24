<?php

use App\Modules\Business\Business;
use App\Modules\Inventory\DefaultUnits;
use App\Modules\Inventory\InventoryItem;
use App\Modules\Inventory\InventoryService;
use App\Modules\Inventory\StockAdjustment;
use App\Modules\Inventory\StockMovement;
use App\Modules\Inventory\UnitOfMeasure;
use App\Modules\Users\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../M4/Setup.php';

/** M7 schema (docs/m7-spec.md "Schema conventions"): units seeding, constraints, append-only ledger, dismissal columns. */
beforeEach(function () {
    m4Setup($this);
    $this->db = fn () => DB::connection('tenant');
    $this->ctx = ($this->in)(fn () => [
        'business' => Business::query()->orderBy('created_at')->value('id'),
        'user' => User::query()->orderBy('created_at')->value('id'),
        'kg' => UnitOfMeasure::query()->where('abbreviation', 'kg')->value('id'),
        'location' => InventoryService::defaultLocationId(Business::query()->orderBy('created_at')->value('id'), $this->main->id),
    ]);
    $this->item = fn (array $extra = []) => ($this->in)(fn () => InventoryItem::create($extra + ['business_id' => $this->ctx['business'],
        'item_code' => 'RICE-'.Str::random(6), 'name' => 'Rice', 'base_unit_id' => $this->ctx['kg']])->id);
    $this->move = fn (string $item, array $extra = []) => ($this->in)(fn () => StockMovement::create($extra + ['business_id' => $this->ctx['business'],
        'inventory_item_id' => $item, 'branch_id' => $this->main->id, 'location_id' => $this->ctx['location'], 'movement_type' => 'adjustment', 'quantity' => '1.500',
        'reference_type' => null, 'reference_id' => null, 'reason' => 'count', 'created_by' => $this->ctx['user']]));
    /** Run raw SQL in the tenant and expect the database to refuse it. */
    $this->refused = fn (Closure $fn) => expect(fn () => ($this->in)($fn))->toThrow(QueryException::class);
});

it('seeds the default units once per business, case-insensitively unique', function () {
    $abbr = ($this->in)(fn () => UnitOfMeasure::query()->where('business_id', $this->ctx['business'])->orderBy('abbreviation')->pluck('abbreviation')->all());
    expect($abbr)->toBe(['bottle', 'g', 'kg', 'l', 'ml', 'pack', 'pcs']);

    ($this->in)(fn () => DefaultUnits::seed($this->ctx['business']));
    expect(($this->in)(fn () => UnitOfMeasure::query()->count()))->toBe(7);
    ($this->refused)(fn () => UnitOfMeasure::create(['business_id' => $this->ctx['business'], 'name' => 'Kilo', 'abbreviation' => 'KG', 'unit_type' => 'weight']));
    ($this->refused)(fn () => UnitOfMeasure::create(['business_id' => $this->ctx['business'], 'name' => 'Box', 'abbreviation' => 'box', 'unit_type' => 'area']));
});

it('seeds units for a business created through the API', function () {
    $id = ($this->req)('owner', 'POST', '/businesses', ['name' => 'Second Co', 'business_code' => 'SECOND', 'country_code' => 'LK',
        'base_currency' => 'LKR', 'timezone' => 'Asia/Colombo'])->assertCreated()->json('data.id');
    expect(($this->in)(fn () => UnitOfMeasure::query()->where('business_id', $id)->count()))->toBe(7);
});

it('keeps item codes unique per business and checks status and minimum stock', function () {
    ($this->item)(['item_code' => 'COLA']);
    ($this->refused)(fn () => InventoryItem::create(['business_id' => $this->ctx['business'], 'item_code' => 'COLA', 'name' => 'x', 'base_unit_id' => $this->ctx['kg']]));
    ($this->refused)(fn () => InventoryItem::create(['business_id' => $this->ctx['business'], 'item_code' => 'A1', 'name' => 'x', 'base_unit_id' => $this->ctx['kg'], 'status' => 'gone']));
    ($this->refused)(fn () => InventoryItem::create(['business_id' => $this->ctx['business'], 'item_code' => 'A2', 'name' => 'x', 'base_unit_id' => $this->ctx['kg'], 'minimum_stock' => '-1']));
});

it('checks branch thresholds, link quantities and allows negative balances', function () {
    $item = ($this->item)();
    $row = fn (array $x) => $x + ['inventory_item_id' => $item, 'branch_id' => $this->main->id, 'business_id' => $this->ctx['business']];
    ($this->refused)(fn () => ($this->db)()->table('inventory_item_branch_settings')->insert($row(['reorder_level' => '-1'])));
    ($this->refused)(fn () => ($this->db)()->table('inventory_item_branch_settings')->insert($row(['reorder_level' => '1', 'reorder_quantity' => '0'])));
    ($this->in)(fn () => ($this->db)()->table('inventory_item_branch_settings')->insert($row(['reorder_level' => '2.5'])));

    ($this->in)(fn () => ($this->db)()->table('stock_balances')->insert($row(['quantity_on_hand' => '-3.250', 'location_id' => $this->ctx['location']])));
    expect(($this->in)(fn () => ($this->db)()->table('stock_balances')->value('quantity_on_hand')))->toBe('-3.250');

    $link = fn (string $q) => ['menu_item_id' => $this->ids['teaItem'], 'inventory_item_id' => $item, 'business_id' => $this->ctx['business'], 'quantity_per_sale' => $q];
    ($this->refused)(fn () => ($this->db)()->table('menu_item_stock_links')->insert($link('0')));
    ($this->in)(fn () => ($this->db)()->table('menu_item_stock_links')->insert($link('0.250')));
    ($this->refused)(fn () => ($this->db)()->table('menu_item_stock_links')->insert($link('1')));
});

it('makes stock movements append-only in the model and the database', function () {
    $item = ($this->item)();
    $m = ($this->move)($item);

    expect(fn () => ($this->in)(fn () => $m->update(['quantity' => '2'])))->toThrow(LogicException::class);
    expect(fn () => ($this->in)(fn () => $m->delete()))->toThrow(LogicException::class);
    ($this->refused)(fn () => ($this->db)()->table('stock_movements')->where('id', $m->id)->update(['quantity' => '2']));
    ($this->refused)(fn () => ($this->db)()->table('stock_movements')->where('id', $m->id)->delete());
    expect(($this->in)(fn () => StockMovement::query()->value('quantity')))->toBe('1.500');
});

it('checks movement type, non-zero quantity and sale references, and guards one sale row per order and item', function () {
    $item = ($this->item)();
    ($this->refused)(fn () => ($this->move)($item, ['movement_type' => 'transfer']));
    ($this->refused)(fn () => ($this->move)($item, ['quantity' => '0']));
    ($this->refused)(fn () => ($this->move)($item, ['movement_type' => 'sale', 'quantity' => '-1']));

    $order = (string) Str::uuid();
    ($this->move)($item, ['movement_type' => 'sale', 'quantity' => '-1', 'reference_type' => 'order', 'reference_id' => $order]);
    ($this->refused)(fn () => ($this->move)($item, ['movement_type' => 'sale', 'quantity' => '-1', 'reference_type' => 'order', 'reference_id' => $order]));
    ($this->move)($item, ['quantity' => '-1', 'reference_type' => 'order', 'reference_id' => $order]); // adjustments are not guarded
    expect(($this->in)(fn () => StockMovement::query()->count()))->toBe(2);
});

it('numbers adjustments uniquely per branch, never deletes them and freezes their items', function () {
    $item = ($this->item)();
    $adj = fn (string $no, string $reason = 'Weekly count') => StockAdjustment::create(['business_id' => $this->ctx['business'], 'branch_id' => $this->main->id,
        'adjustment_number' => $no, 'reason' => $reason, 'created_by' => $this->ctx['user']]);
    $a = ($this->in)(fn () => $adj('ADJ-1'));
    ($this->refused)(fn () => $adj('ADJ-1'));
    ($this->refused)(fn () => $adj('ADJ-2', ' x '));
    ($this->refused)(fn () => ($this->db)()->table('stock_adjustments')->where('id', $a->id)->update(['status' => 'draft']));
    ($this->refused)(fn () => ($this->db)()->table('stock_adjustments')->where('id', $a->id)->delete());

    $line = fn (string $after) => ($this->db)()->table('stock_adjustment_items')->insert(['id' => (string) Str::uuid(), 'adjustment_id' => $a->id,
        'inventory_item_id' => $item, 'quantity_before' => '1', 'quantity_after' => $after]);
    ($this->refused)(fn () => $line('1'));
    ($this->in)(fn () => $line('5'));
    ($this->refused)(fn () => $line('6'));
    ($this->refused)(fn () => ($this->db)()->table('stock_adjustment_items')->update(['quantity_after' => '9']));
    ($this->refused)(fn () => ($this->db)()->table('stock_adjustment_items')->delete());
});

it('ties sale applications to an order in the same branch', function () {
    ($this->refused)(fn () => ($this->db)()->table('inventory_sale_applications')->insert(['order_id' => (string) Str::uuid(), 'branch_id' => $this->main->id]));
});

it('requires dismissed_at and dismissed_by together, only on rejected events', function () {
    $d = ($this->req)('cashier', 'POST', '/sync/devices', ['branch_id' => $this->main->id, 'name' => 'Till 1'])->assertCreated()->json('data.device_id');
    $event = fn (string $status) => ($this->in)(function () use ($d, $status) {
        $id = (string) Str::uuid();
        ($this->db)()->table('offline_sync_events')->insert(['id' => $id, 'device_id' => $d, 'branch_id' => $this->main->id, 'event_uuid' => (string) Str::uuid(),
            'event_type' => 'order.item_voided', 'payload' => '{}', 'request_hash' => str_repeat('a', 64), 'status' => $status, 'processed_by' => $this->ctx['user']]);

        return $id;
    });
    $rejected = $event('rejected');
    $applied = $event('applied');
    $set = fn (string $id, array $cols) => ($this->db)()->table('offline_sync_events')->where('id', $id)->update($cols);

    ($this->refused)(fn () => $set($rejected, ['dismissed_at' => now()]));
    ($this->refused)(fn () => $set($rejected, ['dismissed_by' => $this->ctx['user']]));
    ($this->refused)(fn () => $set($applied, ['dismissed_at' => now(), 'dismissed_by' => $this->ctx['user']]));
    ($this->in)(fn () => $set($rejected, ['dismissed_at' => now(), 'dismissed_by' => $this->ctx['user'], 'dismiss_reason' => 'double tap']));
    expect(($this->in)(fn () => ($this->db)()->table('offline_sync_events')->whereNotNull('dismissed_at')->count()))->toBe(1);
});
