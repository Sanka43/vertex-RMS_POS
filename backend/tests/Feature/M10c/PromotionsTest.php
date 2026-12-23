<?php

use App\Modules\Promotions\Promotion;
use App\Modules\Promotions\PromotionEngine;
use Brick\Math\BigDecimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../M4/Setup.php';

/**
 * M10c c3 (docs/m10c-spec.md §c3): promotions chosen by the server when lines are added.
 * Main branch prices: kottu 1300 + Extra egg 150 = 1450 a unit (kottuLine), tea 250. VAT 18% on every item.
 * "Now" is Friday 2026-12-25 15:00 Asia/Colombo.
 */
beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-25 15:00', 'Asia/Colombo'));
    m4Setup($this);
    $this->o = "/branches/{$this->main->id}/orders";
    $this->cat = fn (string $name) => ($this->in)(fn () => DB::connection('tenant')->table('menu_categories')->where('name', $name)->value('id'));
    $this->promo = fn (array $body, string $who = 'owner') => ($this->req)($who, 'POST', '/promotions', $body + ['business_id' => $this->biz]);
    $this->make = fn (array $body) => ($this->promo)($body)->assertCreated()->json('data');
    $this->order = fn (array $lines, array $extra = []) => ($this->req)('cashier', 'POST', $this->o, $extra + ['order_type' => 'takeaway', 'lines' => $lines])
        ->assertCreated()->json('data');
    $this->audits = fn (string $action) => ($this->in)(fn () => DB::connection('tenant')->table('audit_logs')->where('action', $action)->get());
    $this->kottuPct = fn (string $v = '10', array $extra = []) => ($this->make)(['name' => "Kottu {$v}%", 'type' => 'percent', 'value' => $v, 'item_ids' => [$this->ids['kottuItem']]] + $extra);
});

afterEach(fn () => Carbon::setTestNow());

it('applies a percent item promotion and a fixed category promotion, capped at the unit price', function () {
    $p = ($this->kottuPct)();
    ($this->make)(['name' => 'Tea free', 'type' => 'fixed', 'value' => '300', 'category_ids' => [($this->cat)('Beverages')]]);
    $o = ($this->order)([($this->kottuLine)(2), ($this->teaLine)(2)]);
    [$kottu, $tea] = $o['lines'];
    expect($kottu['line_subtotal'])->toBe('2900.00')
        ->and($kottu['promotion'])->toBe(['id' => $p['id'], 'name' => 'Kottu 10%', 'discount' => '290.00'])
        ->and($tea['promotion']['discount'])->toBe('500.00'); // 300 off a 250 tea is capped at 250 a unit

    ($this->make)(['name' => 'Tea 50 off', 'type' => 'fixed', 'value' => '50', 'category_ids' => [($this->cat)('Beverages')]]);
    $o = ($this->order)([($this->teaLine)(3)]);
    expect($o['lines'][0]['promotion']['name'])->toBe('Tea free'); // best of: 750 beats 150
});

it('picks the single best promotion per line with no stacking, lowest id on a tie', function () {
    ($this->kottuPct)('10');
    $fixed = ($this->make)(['name' => 'Kottu 200 off', 'type' => 'fixed', 'value' => '200', 'category_ids' => [($this->cat)('Kottu')]]);
    $line = ($this->order)([($this->kottuLine)(2)])['lines'][0];
    expect($line['promotion']['id'])->toBe($fixed['id'])->and($line['promotion']['discount'])->toBe('400.00');

    $a = ($this->make)(['name' => 'Tie A', 'type' => 'fixed', 'value' => '100', 'item_ids' => [$this->ids['teaItem']]]);
    $b = ($this->make)(['name' => 'Tie B', 'type' => 'percent', 'value' => '40', 'item_ids' => [$this->ids['teaItem']]]);
    $line = ($this->order)([($this->teaLine)(1)])['lines'][0];
    expect($line['promotion']['id'])->toBe(min($a['id'], $b['id']))->and($line['promotion']['discount'])->toBe('100.00');
});

it('honours the date window, branch scope and active flag', function () {
    ($this->kottuPct)('10', ['ends_at' => '2026-12-24']);
    ($this->kottuPct)('11', ['starts_at' => '2026-12-26']);
    ($this->kottuPct)('12', ['branch_id' => $this->kandy->id]);
    ($this->kottuPct)('13', ['active' => false]);
    expect(($this->order)([($this->kottuLine)(1)])['lines'][0]['promotion'])->toBeNull();

    ($this->kottuPct)('5', ['starts_at' => '2026-12-25', 'ends_at' => '2026-12-25', 'branch_id' => $this->main->id]);
    expect(($this->order)([($this->kottuLine)(1)])['lines'][0]['promotion']['name'])->toBe('Kottu 5%');
});

it('runs a weekday happy hour, including a window past midnight that belongs to the day it started', function () {
    $p = new Promotion(['weekdays' => [5], 'time_from' => '22:00:00', 'time_to' => '02:00:00']);
    $at = fn (string $t) => PromotionEngine::runsAt($p, Carbon::parse($t, 'Asia/Colombo'));
    expect($at('2026-12-25 23:00'))->toBeTrue()   // Friday night
        ->and($at('2026-12-26 01:30'))->toBeTrue() // Saturday early: still Friday's window
        ->and($at('2026-12-26 02:00'))->toBeFalse()
        ->and($at('2026-12-25 01:00'))->toBeFalse() // Thursday's window
        ->and($at('2026-12-25 21:59'))->toBeFalse()
        ->and($at('2026-12-26 23:00'))->toBeFalse();

    ($this->make)(['name' => 'Happy hour', 'type' => 'percent', 'value' => '20', 'category_ids' => [($this->cat)('Beverages')],
        'weekdays' => [5], 'time_from' => '14:00', 'time_to' => '16:00']);
    expect(($this->order)([($this->teaLine)(1)])['lines'][0]['promotion']['discount'])->toBe('50.00');
    Carbon::setTestNow(Carbon::parse('2026-12-25 16:00', 'Asia/Colombo'));
    expect(($this->order)([($this->teaLine)(1)])['lines'][0]['promotion'])->toBeNull();
});

it('ignores client-sent prices and discounts, and keeps existing lines when a promotion changes', function () {
    $p = ($this->kottuPct)('10');
    $o = ($this->order)([($this->kottuLine)(1) + ['unit_price' => '1', 'line_subtotal' => '1', 'promotion_id' => null,
        'promotion_discount' => '1400', 'line_discount_amount' => '1400', 'discount_amount' => '1400']]);
    expect($o['lines'][0]['unit_price'])->toBe('1300.00')->and($o['lines'][0]['promotion']['discount'])->toBe('145.00')
        ->and($o['lines'][0]['discount_amount'])->toBe('0.00');

    ($this->req)('owner', 'PATCH', "/promotions/{$p['id']}", ['value' => '50'])->assertOk()->assertJsonPath('data.value', '50.00');
    $again = ($this->req)('cashier', 'GET', "{$this->o}/{$o['id']}")->assertOk()->json('data');
    expect($again['lines'][0]['promotion']['discount'])->toBe('145.00');
});

it('taxes the price after the promotion and applies a manual bill discount to the post-promotion subtotal', function () {
    ($this->make)(['name' => 'Half tea', 'type' => 'percent', 'value' => '50', 'item_ids' => [$this->ids['teaItem']]]);
    $o = ($this->order)([($this->teaLine)(2)]); // 500 gross, 250 promotion
    $b = ($this->req)('cashier', 'POST', "{$this->o}/{$o['id']}/bill", ['version' => $o['version']])->assertCreated()->json('data');
    expect($b['subtotal'])->toBe('500.00')->and($b['discount_total'])->toBe('250.00')->and($b['promotion_total'])->toBe('250.00')
        ->and($b['tax_total'])->toBe('45.00')->and($b['grand_total'])->toBe('295.00')
        ->and($b['lines'][0]['promotion_name'])->toBe('Half tea')->and($b['lines'][0]['promotion_discount'])->toBe('250.00')
        ->and($b['lines'][0]['net_amount'])->toBe('250.00');

    $o = ($this->order)([($this->teaLine)(2)]);
    $o = ($this->req)('cashier', 'PUT', "{$this->o}/{$o['id']}/discount", ['version' => $o['version'], 'type' => 'percent', 'value' => '10', 'reason' => 'Regular'])
        ->assertOk()->json('data');
    $b = ($this->req)('cashier', 'POST', "{$this->o}/{$o['id']}/bill", ['version' => $o['version']])->assertCreated()->json('data');
    expect($b['discount_total'])->toBe('275.00')->and($b['tax_total'])->toBe('40.50')->and($b['grand_total'])->toBe('265.50');
});

it('evaluates offline lines at their client time, with a future time treated as now', function () {
    ($this->make)(['name' => 'Lunch tea', 'type' => 'percent', 'value' => '20', 'item_ids' => [$this->ids['teaItem']],
        'time_from' => '14:00', 'time_to' => '14:30']);
    $device = ($this->req)('cashier', 'POST', '/sync/devices', ['branch_id' => $this->main->id, 'name' => 'Till 1'])->assertCreated()->json('data.device_id');
    $uid = ($this->in)(fn () => DB::connection('tenant')->table('users')->where('email', "cashier@{$this->tenant->slug}.test")->value('id'));
    $sale = function (Carbon $at) use ($uid) {
        $c = (string) Str::uuid();
        $ev = fn (string $type, array $p) => ['event_uuid' => (string) Str::uuid(), 'event_type' => $type, 'occurred_at' => $at->toIso8601String(), 'user_id' => $uid, 'payload' => $p];

        return [$c, [
            $ev('order.created', ['client_order_id' => $c, 'branch_id' => $this->main->id, 'order_type' => 'takeaway', 'tax_total' => '0.00', 'grand_total' => '0.00']),
            $ev('order.item_added', ['client_order_id' => $c, 'client_line_id' => (string) Str::uuid(), 'menu_item_id' => $this->ids['teaItem'],
                'variant_id' => $this->ids['tea'], 'quantity' => 1, 'unit_price' => '250.00']),
        ]];
    };
    $line = fn (string $c) => ($this->in)(fn () => DB::connection('tenant')->table('order_lines')
        ->join('orders', 'orders.id', '=', 'order_lines.order_id')->where('orders.client_order_id', $c)->first(['promotion_name', 'promotion_discount']));

    [$c1, $events] = $sale(Carbon::parse('2026-12-25 14:10', 'Asia/Colombo'));
    ($this->req)('cashier', 'POST', '/sync/push', ['device_id' => $device, 'events' => $events])->assertOk();
    expect($line($c1)->promotion_name)->toBe('Lunch tea')->and($line($c1)->promotion_discount)->toBe('50.00');

    Carbon::setTestNow(Carbon::parse('2026-12-25 13:58', 'Asia/Colombo'));
    // New device: the clock moves back, so the first device's last_sync_at floor would send this line to conflicts.
    $device2 = ($this->req)('cashier', 'POST', '/sync/devices', ['branch_id' => $this->main->id, 'name' => 'Till 2'])->assertCreated()->json('data.device_id');
    [$c2, $events] = $sale(Carbon::parse('2026-12-25 14:01', 'Asia/Colombo')); // 3 minutes ahead of the server
    ($this->req)('cashier', 'POST', '/sync/push', ['device_id' => $device2, 'events' => $events])->assertOk();
    expect($line($c2)->promotion_name)->toBeNull()->and($line($c2)->promotion_discount)->toBe('0.00');
});

it('keeps split bill parts summing exactly with promotions on the lines', function () {
    ($this->kottuPct)('7');
    $o = ($this->order)([($this->kottuLine)(1), ($this->teaLine)(1)], ['order_type' => 'delivery', 'customer_name' => 'Nimal',
        'customer_phone' => '0771234567', 'delivery_address' => '12 Galle Road', 'delivery_fee' => '99.99']);
    $b = ($this->req)('cashier', 'POST', "{$this->o}/{$o['id']}/bill", ['version' => $o['version']])->assertCreated()->json('data');
    [$kottu, $tea] = array_column($b['lines'], 'id');
    $s = ($this->req)('cashier', 'POST', "/branches/{$this->main->id}/bills/{$b['id']}/split", ['version' => $o['version'] + 1, 'mode' => 'item', 'parts' => [
        ['lines' => [['bill_line_id' => $kottu, 'quantity' => '0.333'], ['bill_line_id' => $tea, 'quantity' => 1]]],
        ['lines' => [['bill_line_id' => $kottu, 'quantity' => '0.333']]],
        ['lines' => [['bill_line_id' => $kottu, 'quantity' => '0.334']]],
    ]])->assertCreated()->json('data');
    foreach (['subtotal', 'discount_total', 'tax_total', 'delivery_fee', 'grand_total'] as $c) {
        expect((string) array_reduce($s['splits'], fn ($t, $p) => $t->plus($p[$c]), BigDecimal::zero())->toScale(2))->toBe($b[$c]);
    }
    expect($b['promotion_total'])->toBe('101.50');
});

it('shows a Promotions total on the sales summary', function () {
    ($this->make)(['name' => 'Half tea', 'type' => 'percent', 'value' => '50', 'item_ids' => [$this->ids['teaItem']]]);
    $o = ($this->order)([($this->teaLine)(2)]);
    $b = ($this->req)('cashier', 'POST', "{$this->o}/{$o['id']}/bill", ['version' => $o['version']])->assertCreated()->json('data');
    ($this->req)('cashier', 'POST', "/branches/{$this->main->id}/bills/{$b['id']}/payments", ['version' => $o['version'] + 1,
        'payments' => [['method' => 'cash', 'amount' => $b['grand_total']]]])->assertCreated();
    $r = ($this->req)('owner', 'GET', '/reports/sales-summary?'.http_build_query(['from' => '2026-12-25', 'to' => '2026-12-25', 'branch_ids' => [$this->main->id]]))->assertOk();
    expect($r->json('data.totals.promotions'))->toBe('250.00')->and($r->json('data.totals.discounts'))->toBe('250.00');
});

it('lets only menu managers change promotions, validates them, audits, and soft-deletes one in use', function () {
    ($this->promo)(['name' => 'X', 'type' => 'percent', 'value' => '10', 'item_ids' => [$this->ids['teaItem']]], 'cashier')->assertForbidden();
    ($this->promo)(['name' => 'X', 'type' => 'percent', 'value' => '101', 'item_ids' => [$this->ids['teaItem']]])->assertStatus(422);
    ($this->promo)(['name' => 'X', 'type' => 'percent', 'value' => '10'])->assertStatus(422)->assertJsonValidationErrors(['item_ids'], 'error.details');
    ($this->promo)(['name' => 'X', 'type' => 'fixed', 'value' => '10', 'item_ids' => [$this->ids['teaItem']], 'time_from' => '10:00'])
        ->assertStatus(422)->assertJsonValidationErrors(['time_to'], 'error.details');
    ($this->promo)(['name' => 'X', 'type' => 'fixed', 'value' => '10', 'item_ids' => [$this->ids['teaItem']], 'starts_at' => '2026-12-26', 'ends_at' => '2026-12-25'])
        ->assertStatus(422)->assertJsonValidationErrors(['ends_at'], 'error.details');

    $unused = ($this->make)(['name' => 'Unused', 'type' => 'fixed', 'value' => '10', 'item_ids' => [$this->ids['kottuItem']], 'active' => false]);
    $used = ($this->make)(['name' => 'Used', 'type' => 'fixed', 'value' => '10', 'item_ids' => [$this->ids['teaItem']], 'weekdays' => [5, 1]]);
    expect($used['weekdays'])->toBe([1, 5])->and(($this->audits)('promotion_created'))->toHaveCount(2);
    ($this->req)('cashier', 'GET', '/promotions')->assertOk();
    ($this->req)('cashier', 'PATCH', "/promotions/{$used['id']}", ['active' => false])->assertForbidden();
    ($this->req)('owner', 'PATCH', "/promotions/{$used['id']}", ['name' => 'Used tea'])->assertOk();
    expect(json_decode(($this->audits)('promotion_updated')->first()->new_values, true))->toBe(['name' => 'Used tea']);

    $o = ($this->order)([($this->teaLine)(1)]);
    ($this->req)('owner', 'DELETE', "/promotions/{$unused['id']}")->assertOk()->assertJsonPath('data.kept_for_history', false);
    ($this->req)('owner', 'DELETE', "/promotions/{$used['id']}")->assertOk()->assertJsonPath('data.kept_for_history', true);
    ($this->req)('owner', 'GET', "/promotions/{$used['id']}")->assertNotFound();
    expect(($this->audits)('promotion_deleted'))->toHaveCount(2)
        ->and(($this->in)(fn () => Promotion::withTrashed()->whereKey([$unused['id'], $used['id']])->pluck('name')->all()))->toBe(['Used tea'])
        ->and(($this->req)('cashier', 'GET', "{$this->o}/{$o['id']}")->json('data.lines.0.promotion.name'))->toBe('Used tea');
    expect(($this->order)([($this->teaLine)(1)])['lines'][0]['promotion'])->toBeNull();
});
