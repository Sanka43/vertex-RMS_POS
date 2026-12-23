<?php

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../M10/QrSetup.php';

/**
 * M10c §c3 gaps (Vera): receipt lines/totals, QR ordering, happy hour past midnight end to end,
 * offline client discount ignored, history kept on bill/receipt after delete. Now = Friday 2026-12-25 15:00 Colombo.
 */
beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-25 15:00', 'Asia/Colombo'));
    qrSetup($this);
    Cache::flush();
    $this->o = "/branches/{$this->main->id}/orders";
    $this->make = fn (array $body) => ($this->req)('owner', 'POST', '/promotions', $body + ['business_id' => $this->biz])->assertCreated()->json('data');
    $this->halfTea = fn () => ($this->make)(['name' => 'Half tea', 'type' => 'percent', 'value' => '50', 'item_ids' => [$this->ids['teaItem']]]);
    $this->order = fn (array $lines) => ($this->req)('cashier', 'POST', $this->o, ['order_type' => 'takeaway', 'lines' => $lines])->assertCreated()->json('data');
});

afterEach(fn () => Carbon::setTestNow());

it('prints promotion lines and the promotion total on the receipt, and keeps them after the promotion is deleted', function () {
    $p = ($this->halfTea)();
    $o = ($this->order)([($this->teaLine)(2), ($this->kottuLine)(1)]);
    $b = ($this->req)('cashier', 'POST', "{$this->o}/{$o['id']}/bill", ['version' => $o['version']])->assertCreated()->json('data');
    ($this->req)('cashier', 'POST', "/branches/{$this->main->id}/bills/{$b['id']}/payments", ['version' => $o['version'] + 1,
        'payments' => [['method' => 'cash', 'amount' => $b['grand_total']]]])->assertCreated();

    ($this->req)('owner', 'DELETE', "/promotions/{$p['id']}")->assertOk()->assertJsonPath('data.kept_for_history', true);

    $r = ($this->req)('cashier', 'GET', "/branches/{$this->main->id}/bills/{$b['id']}/receipt")->assertOk()->json('data');
    $tea = collect($r['lines'])->firstWhere('promotion_name', 'Half tea');
    expect($tea)->not->toBeNull()->and($tea['promotion_discount'])->toBe('250.00')
        ->and(collect($r['lines'])->where('promotion_name', null)->first()['promotion_discount'])->toBe('0.00')
        ->and($r['totals']['promotion_total'])->toBe('250.00')
        ->and($r['totals']['grand_total'])->toBe($b['grand_total']);
    $again = ($this->req)('cashier', 'GET', "/branches/{$this->main->id}/bills/{$b['id']}")->assertOk()->json('data');
    expect($again['promotion_total'])->toBe('250.00');
});

it('applies the promotion on a QR order server-side and ignores client prices', function () {
    ($this->halfTea)();
    $order = ($this->seat)('T1'); // seated tea line (staff) also gets the promotion
    $tok = ($this->tokenFor)('T1')['token'];
    [$menu, $c] = ($this->scan)($tok);
    $menu->assertOk();
    expect(str_contains($menu->getContent(), '"promotion":{"name":"Half tea","price":"125.00"}'))->toBeTrue();

    ($this->submit)($tok, $c, [($this->qrLine)(2, ['unit_price' => '1', 'price' => '1', 'discount' => '499', 'promotion_discount' => '499', 'promotion_id' => null])])
        ->assertSuccessful();
    $line = ($this->qrLines)($order['id'])->first();
    expect($line->promotion_name)->toBe('Half tea')
        ->and((string) $line->promotion_discount)->toBe('250.00')
        ->and((string) $line->unit_price)->toBe('250.00');
});

it('applies a Friday happy hour past midnight to a Saturday 00:30 order and not after it closes', function () {
    ($this->make)(['name' => 'Late tea', 'type' => 'fixed', 'value' => '100', 'item_ids' => [$this->ids['teaItem']],
        'weekdays' => [5], 'time_from' => '22:00', 'time_to' => '02:00']);
    expect(($this->order)([($this->teaLine)(1)])['lines'][0]['promotion'])->toBeNull(); // Friday 15:00

    Carbon::setTestNow(Carbon::parse('2026-12-26 00:30', 'Asia/Colombo'));
    expect(($this->order)([($this->teaLine)(1)])['lines'][0]['promotion']['discount'])->toBe('100.00');

    Carbon::setTestNow(Carbon::parse('2026-12-26 02:30', 'Asia/Colombo')); // after Friday's window closed
    expect(($this->order)([($this->teaLine)(1)])['lines'][0]['promotion'])->toBeNull();
});

it('ignores offline client discount fields and uses the server promotion', function () {
    ($this->halfTea)();
    $device = ($this->req)('cashier', 'POST', '/sync/devices', ['branch_id' => $this->main->id, 'name' => 'Till 2'])->assertCreated()->json('data.device_id');
    $uid = ($this->in)(fn () => DB::connection('tenant')->table('users')->where('email', "cashier@{$this->tenant->slug}.test")->value('id'));
    $c = (string) Str::uuid();
    $ev = fn (string $type, array $p) => ['event_uuid' => (string) Str::uuid(), 'event_type' => $type,
        'occurred_at' => now()->subMinutes(5)->toIso8601String(), 'user_id' => $uid, 'payload' => $p];
    ($this->req)('cashier', 'POST', '/sync/push', ['device_id' => $device, 'events' => [
        $ev('order.created', ['client_order_id' => $c, 'branch_id' => $this->main->id, 'order_type' => 'takeaway', 'tax_total' => '0.00', 'grand_total' => '0.00']),
        $ev('order.item_added', ['client_order_id' => $c, 'client_line_id' => (string) Str::uuid(), 'menu_item_id' => $this->ids['teaItem'],
            'variant_id' => $this->ids['tea'], 'quantity' => 2, 'unit_price' => '1.00', 'promotion_discount' => '499', 'promotion_name' => 'Fake', 'discount_amount' => '499']),
    ]])->assertOk();
    $l = ($this->in)(fn () => DB::connection('tenant')->table('order_lines')->join('orders', 'orders.id', '=', 'order_lines.order_id')
        ->where('orders.client_order_id', $c)->first(['order_lines.unit_price', 'promotion_name', 'promotion_discount']));
    expect((string) $l->unit_price)->toBe('250.00')->and($l->promotion_name)->toBe('Half tea')->and((string) $l->promotion_discount)->toBe('250.00');
});

it('prices a backdated offline line at the start of today, so an ended promotion window does not apply', function () {
    $p = ($this->make)(['name' => 'Eve tea', 'type' => 'percent', 'value' => '50', 'item_ids' => [$this->ids['teaItem']]]);
    ($this->in)(fn () => DB::connection('tenant')->table('promotions')->where('id', $p['id'])->update(['ends_at' => '2026-12-24'])); // ended yesterday
    $device = ($this->req)('cashier', 'POST', '/sync/devices', ['branch_id' => $this->main->id, 'name' => 'Till 3'])->assertCreated()->json('data.device_id');
    $uid = ($this->in)(fn () => DB::connection('tenant')->table('users')->where('email', "cashier@{$this->tenant->slug}.test")->value('id'));
    $c = (string) Str::uuid();
    $ev = fn (string $type, array $p) => ['event_uuid' => (string) Str::uuid(), 'event_type' => $type,
        'occurred_at' => Carbon::parse('2026-12-24 15:00', 'Asia/Colombo')->toIso8601String(), 'user_id' => $uid, 'payload' => $p];
    ($this->req)('cashier', 'POST', '/sync/push', ['device_id' => $device, 'events' => [
        $ev('order.created', ['client_order_id' => $c, 'branch_id' => $this->main->id, 'order_type' => 'takeaway', 'tax_total' => '0.00', 'grand_total' => '0.00']),
        $ev('order.item_added', ['client_order_id' => $c, 'client_line_id' => (string) Str::uuid(), 'menu_item_id' => $this->ids['teaItem'],
            'variant_id' => $this->ids['tea'], 'quantity' => 1, 'unit_price' => '250.00']),
    ]])->assertOk();
    $l = ($this->in)(fn () => DB::connection('tenant')->table('order_lines')->join('orders', 'orders.id', '=', 'order_lines.order_id')
        ->where('orders.client_order_id', $c)->first(['promotion_name', 'promotion_discount']));
    expect($l->promotion_name)->toBeNull()->and((string) $l->promotion_discount)->toBe('0.00');
});
