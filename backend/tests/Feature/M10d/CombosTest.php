<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../M5/Setup.php';

/**
 * M10d §d4: combos. "Rice & Curry Combo" 1800.00 at MAIN, no tax links.
 * Main (1..2): Chicken Kottu (default, +0), Cheese Kottu (+200, routed to Grill). Drink (1..1): Ceylon Tea (default, non-kitchen), Lime Juice (+100).
 */
beforeEach(function () {
    m5Setup($this);
    ($this->in)(fn () => DB::connection('tenant')->table('user_roles')
        ->where('user_id', DB::connection('tenant')->table('users')->where('email', "manager@{$this->tenant->slug}.test")->value('id'))->update(['branch_id' => null]));
    Cache::flush();
    $cat = ($this->in)(fn () => DB::connection('tenant')->table('menu_items')->where('id', $this->ids['kottuItem'])->value('category_id'));
    $this->combo = ($this->req)('manager', 'POST', '/menu-items', ['business_id' => $this->biz, 'category_id' => $cat, 'name' => 'Rice & Curry Combo',
        'base_price' => '1800.00', 'kind' => 'combo'])->assertCreated()->json('data');
    $this->comboVariant = $this->combo['variants'][0]['id'];
    $this->groups = [
        ['name' => 'Main', 'min_select' => 1, 'max_select' => 2, 'choices' => [
            ['item_variant_id' => $this->ids['kottu'], 'is_default' => true], ['item_variant_id' => $this->ids['cheeseKottu'], 'price_delta' => '200.00']]],
        ['name' => 'Drink', 'min_select' => 1, 'max_select' => 1, 'choices' => [
            ['item_variant_id' => $this->ids['tea'], 'is_default' => true], ['item_variant_id' => $this->ids['limeJuice'], 'price_delta' => '100.00']]],
    ];
    $this->putGroups = fn (array $groups, string $who = 'manager', ?string $item = null) => ($this->req)($who, 'PUT', '/menu-items/'.($item ?? $this->combo['id']).'/combo-groups', ['groups' => $groups]);
    $this->g = collect(($this->putGroups)($this->groups)->assertOk()->json('data.combo_groups'))->keyBy('name')->map->id;
    $this->pick = fn (string $group, string $variant) => ['group_id' => $this->g[$group], 'item_variant_id' => $this->ids[$variant]];
    $this->comboLine = fn (?array $components = null, int $qty = 1) => ['item_variant_id' => $this->comboVariant, 'quantity' => $qty]
        + ($components === null ? [] : ['components' => $components]);
    $this->addCombo = fn (?array $components = null) => ($this->req)('cashier', 'POST', "{$this->b}/orders", ['order_type' => 'takeaway', 'lines' => [($this->comboLine)($components)]]);
});

afterEach(fn () => Carbon::setTestNow());

it('manages combo groups with menu.manage, keeps group ids, audits, and refuses nesting', function () {
    $item = ($this->req)('manager', 'GET', "/menu-items/{$this->combo['id']}")->assertOk()->json('data');
    expect($item['kind'])->toBe('combo')->and($item['combo_groups'])->toHaveCount(2)
        ->and($item['combo_groups'][0]['choices'][1])->toMatchArray(['name' => 'Cheese Kottu', 'price_delta' => '200.00', 'is_default' => false]);

    // Sending ids back keeps them; dropping a group removes it.
    $again = ($this->putGroups)([['id' => $this->g['Main']] + $this->groups[0]])->assertOk()->json('data.combo_groups');
    expect($again)->toHaveCount(1)->and($again[0]['id'])->toBe($this->g['Main']);

    ($this->putGroups)($this->groups, 'cashier')->assertForbidden();
    ($this->putGroups)([['name' => 'X', 'min_select' => 2, 'max_select' => 1, 'choices' => [['item_variant_id' => $this->ids['tea']]]]])->assertUnprocessable();
    ($this->putGroups)([['name' => 'X', 'min_select' => 1, 'max_select' => 1, 'choices' => [['item_variant_id' => $this->ids['tea']], ['item_variant_id' => $this->ids['tea']]]]])->assertUnprocessable();
    ($this->putGroups)([['name' => 'X', 'min_select' => 1, 'max_select' => 1, 'choices' => [['item_variant_id' => $this->comboVariant]]]])
        ->assertUnprocessable()->assertJsonValidationErrors('groups.0.choices.0.item_variant_id', 'error.details');
    ($this->putGroups)($this->groups, 'manager', $this->ids['teaItem'])->assertUnprocessable()->assertJsonPath('error.code', 'not_a_combo');
    // Kottu is a combo choice, so it cannot become a combo.
    ($this->req)('manager', 'PATCH', "/menu-items/{$this->ids['kottuItem']}", ['kind' => 'combo'])->assertUnprocessable()->assertJsonPath('error.code', 'combo_nesting');

    expect(($this->in)(fn () => DB::connection('tenant')->table('audit_logs')->where('action', 'combo_groups_changed')->count()))->toBe(2);
});

it('prices a combo on the server from its own price plus upgrades and stores the components', function () {
    $o = ($this->addCombo)([($this->pick)('Main', 'kottu'), ($this->pick)('Main', 'cheeseKottu'), ($this->pick)('Drink', 'limeJuice')])->assertCreated()->json('data');
    $line = $o['lines'][0];
    expect($line['unit_price'])->toBe('2100.00')->and($line['line_subtotal'])->toBe('2100.00')
        ->and(collect($line['components'])->pluck('name')->all())->toBe(['Chicken Kottu', 'Cheese Kottu', 'Fresh Lime Juice'])
        ->and(collect($line['components'])->pluck('price_delta')->all())->toBe(['0.00', '200.00', '100.00']);
    $rows = ($this->in)(fn () => DB::connection('tenant')->table('order_line_components')->where('order_line_id', $line['id'])->get());
    expect($rows)->toHaveCount(3)->and($rows->pluck('menu_item_id')->unique()->all())->toContain($this->ids['kottuItem'], $this->ids['cheeseItem'], $this->ids['limeItem']);

    // No components sent: the defaults.
    $d = ($this->addCombo)()->assertCreated()->json('data.lines.0');
    expect($d['unit_price'])->toBe('1800.00')->and(collect($d['components'])->pluck('name')->all())->toBe(['Chicken Kottu', 'Ceylon Tea']);

    $audit = ($this->in)(fn () => json_decode(DB::connection('tenant')->table('audit_logs')->where('action', 'line_added')->where('entity_id', $line['id'])->value('new_values'), true));
    expect($audit['components'])->toHaveCount(3);
});

it('refuses a bad combo selection with combo_selection_invalid and per-group details', function () {
    $bad = fn (?array $c) => ($this->addCombo)($c)->assertUnprocessable()->assertJsonPath('error.code', 'combo_selection_invalid');

    $r = $bad([($this->pick)('Main', 'kottu')]); // Drink missing
    expect($r->json('error.details.groups'))->toHaveKey($this->g['Drink']);
    $bad([($this->pick)('Main', 'kottu'), ($this->pick)('Drink', 'tea'), ($this->pick)('Drink', 'limeJuice')]); // Drink max 1
    $bad([($this->pick)('Main', 'kottu'), ['group_id' => $this->g['Drink'], 'item_variant_id' => $this->ids['kottu']]]); // not in that group
    $bad([($this->pick)('Main', 'kottu'), ($this->pick)('Main', 'kottu'), ($this->pick)('Drink', 'tea')]); // twice

    // Component unavailable at the branch, then archived.
    ($this->in)(fn () => DB::connection('tenant')->table('branch_menu_prices')->insert(['id' => (string) Str::uuid(), 'branch_id' => $this->main->id,
        'item_variant_id' => $this->ids['limeJuice'], 'is_available' => false, 'created_at' => now(), 'updated_at' => now()]));
    $bad([($this->pick)('Main', 'kottu'), ($this->pick)('Drink', 'limeJuice')]);
    ($this->req)('manager', 'POST', "/menu-items/{$this->ids['cheeseItem']}/archive")->assertOk();
    $bad([($this->pick)('Main', 'cheeseKottu'), ($this->pick)('Drink', 'tea')]);

    // A plain item with components.
    ($this->req)('cashier', 'POST', "{$this->b}/orders", ['order_type' => 'takeaway', 'lines' => [($this->teaLine)() + ['components' => [($this->pick)('Drink', 'tea')]]]])
        ->assertUnprocessable()->assertJsonPath('error.code', 'combo_selection_invalid');
    expect(($this->in)(fn () => DB::connection('tenant')->table('order_line_components')->count()))->toBe(0);
});

it('checks each component against its schedule', function () {
    Carbon::setTestNow(Carbon::parse('next friday 15:00', 'Asia/Colombo')); // a Friday after the subscription start
    [$day, $start, $end] = [5, '17:00', '18:00'];
    ($this->req)('owner', 'PUT', "/menu-items/{$this->ids['limeItem']}/schedules", ['schedules' => [
        ['branch_id' => null, 'day_of_week' => $day, 'start_time' => $start, 'end_time' => $end]]])->assertOk();
    Cache::flush();
    ($this->addCombo)([($this->pick)('Main', 'kottu'), ($this->pick)('Drink', 'limeJuice')])
        ->assertUnprocessable()->assertJsonPath('error.code', 'combo_selection_invalid');
    ($this->addCombo)([($this->pick)('Main', 'kottu'), ($this->pick)('Drink', 'tea')])->assertCreated();
});

it('sends one ticket item per kitchen component to its own station and derives the line status from them', function () {
    $grill = ($this->station)('Grill', 'GRL');
    ($this->req)('manager', 'PUT', "{$this->b}/kitchen/stations/{$grill['id']}/items", ['menu_item_ids' => [$this->ids['cheeseItem']]])->assertOk();

    $o = ($this->addCombo)([($this->pick)('Main', 'kottu'), ($this->pick)('Main', 'cheeseKottu'), ($this->pick)('Drink', 'tea')])->assertCreated()->json('data');
    ($this->send)($o)->assertCreated();
    $tickets = collect(($this->tickets)()->json('data'))->where('order_id', $o['id'])->keyBy('station_name');
    expect($tickets)->toHaveCount(2)
        ->and($tickets['Grill']['items'])->toHaveCount(1)->and($tickets['Grill']['items'][0])->toMatchArray(['item_name' => 'Cheese Kottu', 'combo_name' => 'Rice & Curry Combo'])
        ->and($tickets->except('Grill')->first()['items'][0]['item_name'])->toBe('Chicken Kottu'); // tea is not a kitchen item

    $lineStatus = fn () => ($this->in)(fn () => DB::connection('tenant')->table('order_lines')->where('id', $o['lines'][0]['id'])->value('kitchen_status'));
    $bump = fn (string $id, string $from) => ($this->req)('kitchen', 'POST', "{$this->b}/kitchen/ticket-items/{$id}/bump", ['from_status' => $from])->assertOk();
    $grillItem = $tickets['Grill']['items'][0]['id'];
    $mainItem = $tickets->except('Grill')->first()['items'][0]['id'];
    $bump($grillItem, 'pending');
    $bump($grillItem, 'preparing');
    expect($lineStatus())->toBe('sent'); // the main kitchen has not started
    $bump($mainItem, 'pending');
    expect($lineStatus())->toBe('preparing');
    $bump($mainItem, 'preparing');
    expect($lineStatus())->toBe('ready');
});

it('cancels every component ticket item when the combo line is voided', function () {
    $grill = ($this->station)('Grill', 'GRL');
    ($this->req)('manager', 'PUT', "{$this->b}/kitchen/stations/{$grill['id']}/items", ['menu_item_ids' => [$this->ids['cheeseItem']]])->assertOk();
    $o = ($this->addCombo)([($this->pick)('Main', 'kottu'), ($this->pick)('Main', 'cheeseKottu'), ($this->pick)('Drink', 'tea')])->assertCreated()->json('data');
    ($this->send)($o)->assertCreated();
    $o = ($this->order)($o['id']);
    ($this->req)('manager', 'POST', "{$this->b}/orders/{$o['id']}/lines/{$o['lines'][0]['id']}/void", ['version' => $o['version'], 'reason' => 'Guest left'])->assertOk();
    $statuses = ($this->in)(fn () => DB::connection('tenant')->table('kitchen_ticket_items')->where('order_line_id', $o['lines'][0]['id'])->pluck('status')->unique()->values()->all());
    expect($statuses)->toBe(['cancelled']);
});

it('accepts combo components on offline order.item_added with the same rules', function () {
    $device = ($this->req)('cashier', 'POST', '/sync/devices', ['branch_id' => $this->main->id, 'name' => 'Till C'])->assertCreated()->json('data.device_id');
    $uid = ($this->in)(fn () => DB::connection('tenant')->table('users')->where('email', "cashier@{$this->tenant->slug}.test")->value('id'));
    $c = (string) Str::uuid();
    $ev = fn (string $type, array $p) => ['event_uuid' => (string) Str::uuid(), 'event_type' => $type, 'occurred_at' => now()->toIso8601String(), 'user_id' => $uid, 'payload' => $p];
    ($this->req)('cashier', 'POST', '/sync/push', ['device_id' => $device, 'events' => [
        $ev('order.created', ['client_order_id' => $c, 'branch_id' => $this->main->id, 'order_type' => 'takeaway', 'tax_total' => '0.00', 'grand_total' => '0.00']),
        $ev('order.item_added', ['client_order_id' => $c, 'client_line_id' => (string) Str::uuid(), 'menu_item_id' => $this->combo['id'], 'variant_id' => $this->comboVariant,
            'quantity' => 1, 'unit_price' => '1.00', 'components' => [($this->pick)('Main', 'cheeseKottu'), ($this->pick)('Drink', 'tea')]]),
    ]])->assertOk();
    $line = ($this->in)(fn () => DB::connection('tenant')->table('order_lines')->join('orders', 'orders.id', '=', 'order_lines.order_id')
        ->where('orders.client_order_id', $c)->first(['order_lines.id', 'unit_price']));
    expect($line->unit_price)->toBe('2000.00')
        ->and(($this->in)(fn () => DB::connection('tenant')->table('order_line_components')->where('order_line_id', $line->id)->pluck('name')->all()))->toBe(['Cheese Kottu', 'Ceylon Tea']);
});

it('exports combos with kind=combo and skips them on import', function () {
    $csv = ($this->req)('owner', 'GET', "/menu-items/export?business_id={$this->biz}")->assertOk()->getContent();
    expect($csv)->toContain(',kind')->toContain('Rice & Curry Combo')->toMatch('/Rice & Curry Combo.*,combo\r\n/');

    $p = ($this->req)('owner', 'POST', '/menu-items/import', ['business_id' => $this->biz, 'mode' => 'preview',
        'file' => UploadedFile::fake()->createWithContent('menu.csv', $csv)])->assertOk()->json('data');
    $row = collect($p['rows'])->firstWhere('name', 'Rice & Curry Combo');
    expect($row['status'])->toBe('skipped')->and($p['counts']['skipped'])->toBe(1)->and($p['counts']['error'])->toBe(0);
});

it('shows combo groups on the POS and QR menus, and respects the combo channel', function () {
    $pos = collect(($this->req)('cashier', 'GET', "{$this->b}/menu")->assertOk()->json('data.categories'))->flatMap(fn ($c) => $c['items'])->firstWhere('id', $this->combo['id']);
    expect($pos['kind'])->toBe('combo')->and($pos['combo_groups'])->toHaveCount(2);
    ($this->req)('manager', 'PATCH', "/menu-items/{$this->combo['id']}", ['channels' => ['qr']])->assertOk();
    ($this->addCombo)()->assertUnprocessable()->assertJsonPath('error.code', 'item_not_on_channel');
});
