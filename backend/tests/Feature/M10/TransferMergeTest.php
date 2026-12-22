<?php

use App\Modules\Kitchen\KitchenTicket;
use App\Modules\Tables\DiningTable;
use Brick\Math\BigDecimal;

require_once __DIR__.'/../M4/Setup.php';

/** M10a §2 transfer, merge, line moves and §3 hold / resume (docs/m10-spec.md). */
beforeEach(function () {
    m4Setup($this);
    $this->b = "/branches/{$this->main->id}";
    $this->dine = fn (string $table, array $lines, string $who = 'cashier') => ($this->req)($who, 'POST', "{$this->b}/orders",
        ['order_type' => 'dine_in', 'table_id' => $this->ids[$table], 'guest_count' => 2, 'lines' => $lines])->assertCreated()->json('data');
    $this->post = fn (array $o, string $action, array $body = [], string $who = 'cashier') => ($this->req)($who, 'POST', "{$this->b}/orders/{$o['id']}/{$action}", ['version' => $o['version']] + $body);
    $this->send = fn (array $o) => ($this->req)('cashier', 'POST', "{$this->b}/orders/{$o['id']}/send", ['version' => $o['version']], ['Idempotency-Key' => ($this->uuid)()])->assertCreated();
    $this->get = fn (string $id) => ($this->req)('cashier', 'GET', "{$this->b}/orders/{$id}")->assertOk()->json('data');
    $this->tableStatus = fn (string $t) => ($this->in)(fn () => DiningTable::query()->find($this->ids[$t])->status);
});

it('transfers an open order to an available table and retags its kitchen tickets', function () {
    $o = ($this->dine)('T1', [($this->kottuLine)(1)]);
    ($this->send)($o);
    $o = ($this->get)($o['id']);
    $moved = ($this->post)($o, 'transfer', ['table_id' => $this->ids['T2']])->assertOk()->json('data');

    expect($moved['table']['code'])->toBe('T2')
        ->and(($this->tableStatus)('T1'))->toBe('available')->and(($this->tableStatus)('T2'))->toBe('occupied')
        ->and(($this->in)(fn () => KitchenTicket::query()->where('order_id', $o['id'])->pluck('table_code')->unique()->all()))->toBe(['T2']);

    // Taken table, stale version, other branch's table.
    ($this->dine)('T3', [($this->teaLine)()]);
    ($this->post)($moved, 'transfer', ['table_id' => $this->ids['T3']])->assertStatus(422)->assertJsonPath('error.code', 'table_unavailable');
    ($this->post)($o, 'transfer', ['table_id' => $this->ids['T1']])->assertStatus(409)->assertJsonPath('error.code', 'order_version_conflict');
    ($this->post)($moved, 'transfer', ['table_id' => $this->ids['K1']])->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
});

it('lets only one of two transfers with the same version through (409)', function () {
    $o = ($this->dine)('T1', [($this->teaLine)()]);
    ($this->post)($o, 'transfer', ['table_id' => $this->ids['T2']])->assertOk();
    app('auth')->forgetGuards();
    ($this->post)($o, 'transfer', ['table_id' => $this->ids['T3']])->assertStatus(409)->assertJsonPath('error.code', 'order_version_conflict');
    expect(($this->tableStatus)('T3'))->toBe('available');
});

it('merges orders: totals add up, sources cancelled, tickets follow, discounts dropped with a warning', function () {
    $target = ($this->dine)('T1', [($this->kottuLine)(1)]);
    $s1 = ($this->dine)('T2', [($this->kottuLine)(2), ($this->teaLine)(2)]);
    $s2 = ($this->dine)('T3', [($this->teaLine)(1)]);
    ($this->send)($s1);
    $s1 = ($this->get)($s1['id']);
    $s1 = ($this->req)('manager', 'PUT', "{$this->b}/orders/{$s1['id']}/discount", ['version' => $s1['version'], 'type' => 'percent', 'value' => '10', 'reason' => 'Regular guest'])->assertOk()->json('data');
    $sum = fn (array ...$orders) => (string) array_reduce($orders, fn ($c, $o) => $c->plus(BigDecimal::of($o['subtotal'])), BigDecimal::zero())->toScale(2);
    $expected = $sum($target, $s1, $s2);

    $res = ($this->post)($target, 'merge', ['source_order_ids' => [$s1['id'], $s2['id']]], 'manager')->assertOk();
    $m = $res->json('data');
    expect($m['subtotal'])->toBe($expected)->and(count($m['lines']))->toBe(4)
        ->and($res->json('meta.warnings.0.code'))->toBe('discount_dropped')
        ->and(collect($m['lines'])->where('kitchen_status', 'sent')->count())->toBe(1) // kept, not re-sent
        ->and(($this->get)($s1['id'])['status'])->toBe('cancelled')
        ->and(($this->get)($s2['id'])['cancel_reason'])->toBe("merged_into:{$target['id']}")
        ->and(($this->tableStatus)('T2'))->toBe('available')->and(($this->tableStatus)('T1'))->toBe('occupied')
        ->and(($this->in)(fn () => KitchenTicket::query()->where('order_id', $target['id'])->pluck('table_code')->unique()->all()))->toBe(['T1']);
});

it('refuses to merge billed, cross-branch or unauthorised orders', function () {
    $target = ($this->dine)('T1', [($this->teaLine)()]);
    [$billed] = ($this->billed)(['order_type' => 'takeaway', 'lines' => [($this->teaLine)()]]);
    ($this->post)($target, 'merge', ['source_order_ids' => [$billed['id']]], 'manager')->assertStatus(422)->assertJsonPath('error.code', 'order_not_mergeable');

    $kandy = ($this->req)('kandy.manager', 'POST', "/branches/{$this->kandy->id}/orders", ['order_type' => 'takeaway', 'lines' => [($this->teaLine)()]])->assertCreated()->json('data');
    ($this->post)($target, 'merge', ['source_order_ids' => [$kandy['id']]], 'manager')->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');

    $other = ($this->dine)('T2', [($this->teaLine)()]);
    ($this->post)($target, 'merge', ['source_order_ids' => [$other['id']]], 'cashier')->assertStatus(403);
    expect(($this->get)($other['id'])['status'])->toBe('open');
});

it('moves lines between orders; a sent ticket moves whole', function () {
    $a = ($this->dine)('T1', [($this->kottuLine)(1), ($this->teaLine)(1)]);
    $b = ($this->dine)('T2', [($this->teaLine)(3)]);
    ($this->send)($a);
    $a = ($this->get)($a['id']);
    $kottu = collect($a['lines'])->firstWhere('item_name', 'Chicken Kottu') ?? $a['lines'][0];

    $res = ($this->post)($a, 'lines/move', ['line_ids' => [$kottu['id']], 'target_order_id' => $b['id']])->assertOk()->json('data');
    expect(count($res['source']['lines']))->toBe(1)->and(count($res['target']['lines']))->toBe(2)
        ->and(($this->in)(fn () => KitchenTicket::query()->where('order_id', $b['id'])->pluck('table_code')->all()))->toBe(['T2']);

    ($this->post)($res['source'], 'lines/move', ['line_ids' => [$res['source']['lines'][0]['id']], 'target_order_id' => $b['id']])
        ->assertStatus(422)->assertJsonPath('error.code', 'move_all_lines');
});

it('holds and resumes: a held order is not sent or billed', function () {
    $o = ($this->req)('cashier', 'POST', "{$this->b}/orders", ['order_type' => 'takeaway', 'lines' => [($this->kottuLine)(1)]])->assertCreated()->json('data');
    $held = ($this->post)($o, 'hold', ['label' => 'Blue shirt'])->assertOk()->json('data');
    expect($held['hold_label'])->toBe('Blue shirt')->and($held['held_by']['id'] ?? null)->not->toBeNull();

    ($this->req)('cashier', 'POST', "{$this->b}/orders/{$o['id']}/send", ['version' => $held['version']], ['Idempotency-Key' => ($this->uuid)()])
        ->assertStatus(422)->assertJsonPath('error.code', 'order_held');
    ($this->post)($held, 'bill')->assertStatus(422)->assertJsonPath('error.code', 'order_held');
    expect(($this->in)(fn () => KitchenTicket::query()->where('order_id', $o['id'])->count()))->toBe(0)
        ->and(($this->req)('cashier', 'GET', "{$this->b}/orders?held=1")->json('data.*.id'))->toBe([$o['id']]);

    $resumed = ($this->post)($held, 'resume')->assertOk()->json('data');
    expect($resumed['held_at'])->toBeNull();
    ($this->post)($resumed, 'bill')->assertCreated();
    expect(($this->in)(fn () => KitchenTicket::query()->where('order_id', $o['id'])->count()))->toBe(1);
});
