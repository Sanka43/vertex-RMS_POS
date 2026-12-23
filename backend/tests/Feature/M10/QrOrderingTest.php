<?php

use App\Modules\Kitchen\KitchenTicket;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/QrSetup.php';

/** M10b acceptance checks #2, #4, #5, #6, #7, #10 and the 30-min expiry job (docs/m10b-security.md §4, §6, §7, §12). */
beforeEach(function () {
    qrSetup($this);
    Cache::flush();
    $this->order = ($this->seat)('T1');
    $this->tok = ($this->tokenFor)('T1')['token'];
    [, $this->c] = ($this->scan)($this->tok);
    $this->tickets = fn () => ($this->in)(fn () => KitchenTicket::query()->where('order_id', $this->order['id'])->count());
    $this->fresh = fn () => ($this->req)('cashier', 'GET', "{$this->b}/orders/{$this->order['id']}")->assertOk()->json('data');
});

it('#2 ignores client prices, tax and discount and saves server prices', function () {
    ($this->branchSet)(['qr_requires_approval' => false]);
    ($this->submit)($this->tok, $this->c, [($this->qrLine)(2, ['price' => '1.00', 'unit_price' => '1.00', 'total' => '2.00', 'tax' => '0', 'discount' => '249'])],
        null, ['total' => '1.00', 'tax_total' => '0', 'discount' => ['type' => 'percent', 'value' => '100']])->assertSuccessful();
    $line = ($this->qrLines)()->first();
    expect((string) $line->unit_price)->toBe('250.00')->and((int) $line->quantity)->toBe(2);
    $o = ($this->fresh)();
    expect($o['discount'] ?? null)->toBeIn([null, '0.00', []]);
});

it('#4 approval on: lines stay off KDS and the bill until approved; reject removes them', function () {
    ($this->branchSet)(['qr_requires_approval' => true]);
    $before = ($this->fresh)()['subtotal'];
    ($this->submit)($this->tok, $this->c, [($this->qrLine)(2)])->assertSuccessful();
    ($this->submit)($this->tok, $this->c, [($this->qrLine)(1)])->assertSuccessful();
    [$a, $r] = ($this->qrLines)()->sortBy('quantity', descending: true)->values()->all();
    expect($a->approved_at)->toBeNull()->and(($this->tickets)())->toBe(0)->and(($this->fresh)()['subtotal'])->toBe($before);

    ($this->req)('cashier', 'POST', "{$this->b}/qr/inbox/{$r->id}/reject", ['reason' => 'Out of stock'])->assertSuccessful();
    ($this->req)('cashier', 'POST', "{$this->b}/qr/inbox/{$a->id}/approve")->assertSuccessful();
    ($this->req)('kandy.manager', 'POST', "{$this->b}/qr/inbox/{$a->id}/approve")->assertForbidden(); // branch scope
    expect(($this->fresh)()['subtotal'])->toBe(number_format((float) $before + 500, 2, '.', ''))
        ->and(($this->qrLines)()->whereNull('deleted_at')->whereNotNull('approved_at'))->toHaveCount(1);
});

it('#4 approval off: lines go straight to stations', function () {
    ($this->branchSet)(['qr_requires_approval' => false]);
    // Tea is not a kitchen item (no ticket), so this check orders kottu.
    ($this->submit)($this->tok, $this->c, [['menu_item_id' => $this->ids['kottuItem'], 'variant_id' => $this->ids['kottu'], 'modifier_ids' => [$this->ids['mild']], 'qty' => 1]])->assertSuccessful();
    expect(($this->qrLines)()->first()->approved_at)->not->toBeNull()->and(($this->tickets)())->toBeGreaterThan(0);
});

it('#5 a second phone joins the same open order; closed session cannot submit; table A session cannot submit to table B', function () {
    ($this->branchSet)(['qr_requires_approval' => false]);
    [, $c2] = ($this->scan)($this->tok, '10.0.0.2');
    ($this->submit)($this->tok, $this->c, [($this->qrLine)()])->assertSuccessful();
    ($this->submit)($this->tok, $c2, [($this->qrLine)()])->assertSuccessful();
    expect(($this->qrLines)()->pluck('order_id')->unique()->all())->toBe([$this->order['id']]);

    ($this->seat)('T2');
    $tokB = ($this->tokenFor)('T2')['token'];
    ($this->submit)($tokB, $this->c, [($this->qrLine)()])->assertForbidden();
    expect(($this->in)(fn () => DB::connection('tenant')->table('qr_sessions')->where('table_id', $this->ids['T2'])->count()))->toBe(0);

    ($this->in)(fn () => DB::connection('tenant')->table('qr_sessions')->update(['closed_at' => now()]));
    ($this->submit)($this->tok, $this->c, [($this->qrLine)()])->assertStatus(409)->assertJsonPath('error.code', 'qr_session_closed');
    ($this->pub)('GET', '/session/orders', [], $this->c)->assertOk();

    // Idle-expired (4 h) session cannot submit either.
    $this->travel(5)->hours();
    ($this->submit)($this->tok, $c2, [($this->qrLine)()])->assertStatus(409);
});

it('#6 enforces value, line, qty caps and strips notes', function () {
    ($this->branchSet)(['qr_requires_approval' => false, 'qr_max_order_value' => '1000.00']);
    ($this->submit)($this->tok, $this->c, [($this->qrLine)(5)])->assertStatus(422)->assertJsonPath('error.code', 'qr_order_too_large'); // 1250
    ($this->submit)($this->tok, $this->c, [($this->qrLine)(21)])->assertStatus(422);
    ($this->submit)($this->tok, $this->c, [($this->qrLine)(0)])->assertStatus(422);
    ($this->branchSet)(['qr_max_order_value' => '50000.00']);
    ($this->submit)($this->tok, $this->c, array_fill(0, 31, ($this->qrLine)()))->assertStatus(422);
    ($this->submit)($this->tok, $this->c, [($this->qrLine)(), ['menu_item_id' => ($this->uuid)(), 'variant_id' => ($this->uuid)(), 'qty' => 1]])->assertStatus(422);
    expect(($this->qrLines)())->toHaveCount(0); // nothing partial

    ($this->submit)($this->tok, $this->c, [($this->qrLine)(1, ['note' => "<script>alert(1)</script>No\x07 sugar".str_repeat('x', 300)])])->assertSuccessful();
    $note = ($this->qrLines)()->first()->note;
    expect($note)->not->toContain('<')->not->toContain("\x07")->and(mb_strlen($note))->toBeLessThanOrEqual(200);
});

it('#7 the same submit_id twice gives one set of lines and the same result', function () {
    ($this->branchSet)(['qr_requires_approval' => false]);
    $id = ($this->uuid)();
    $a = ($this->submit)($this->tok, $this->c, [($this->qrLine)(2)], $id)->assertSuccessful();
    $b = ($this->submit)($this->tok, $this->c, [($this->qrLine)(2)], $id)->assertSuccessful();
    expect($b->json('data'))->toEqual($a->json('data'))->and(($this->qrLines)())->toHaveCount(1);
});

it('#10 transfer, merge and paid bill close the QR sessions', function () {
    $open = fn (string $t) => ($this->in)(fn () => DB::connection('tenant')->table('qr_sessions')->where('table_id', $this->ids[$t])->whereNull('closed_at')->count());
    $post = fn (array $o, string $action, array $body, string $who = 'manager') => ($this->req)($who, 'POST', "{$this->b}/orders/{$o['id']}/{$action}", ['version' => $o['version']] + $body);

    // Transfer T1 -> T3.
    expect($open('T1'))->toBe(1);
    $moved = $post(($this->fresh)(), 'transfer', ['table_id' => $this->ids['T3']])->assertOk()->json('data');
    expect($open('T1'))->toBe(0);

    // Merge: T2 (with a session) into the T3 order.
    $o2 = ($this->seat)('T2');
    $tok2 = ($this->tokenFor)('T2')['token'];
    ($this->scan)($tok2, '10.0.0.5')[0]->assertOk();
    expect($open('T2'))->toBe(1);
    $post($moved, 'merge', ['source_order_ids' => [$o2['id']]])->assertOk();
    expect($open('T2'))->toBe(0);

    // Bill paid on T3.
    $tok3 = ($this->tokenFor)('T3')['token'];
    ($this->scan)($tok3, '10.0.0.6')[0]->assertOk();
    $o = ($this->req)('cashier', 'GET', "{$this->b}/orders/{$moved['id']}")->json('data');
    $bill = ($this->req)('cashier', 'POST', "{$this->b}/orders/{$o['id']}/bill", ['version' => $o['version']])->assertCreated()->json('data');
    ($this->req)('cashier', 'POST', "{$this->b}/bills/{$bill['id']}/payments", ['version' => $o['version'] + 1,
        'payments' => [['method' => 'cash', 'amount' => $bill['balance_due']]]], ['Idempotency-Key' => ($this->uuid)()])->assertSuccessful();
    expect($open('T3'))->toBe(0);
});

it('expires unapproved lines after 30 min in every tenant, each with its own tenant id', function () {
    ($this->branchSet)(['qr_requires_approval' => true]);
    ($this->submit)($this->tok, $this->c, [($this->qrLine)()])->assertSuccessful();

    [$other, $inOther] = qrSecondTenant($this);
    $mgr = $this->json('POST', '/api/v1/auth/login', ['email' => "manager@{$other->slug}.test", 'password' => $this->pw], ['X-Tenant' => $other->slug])->json('data.token');
    [$ob, $ot, $ov, $oi] = $inOther(fn () => [
        $b = DB::connection('tenant')->table('branches')->where('branch_code', 'MAIN')->value('id'),
        DB::connection('tenant')->table('dining_tables')->where('branch_id', $b)->where('code', 'T1')->value('id'),
        DB::connection('tenant')->table('item_variants')->join('menu_items', 'menu_items.id', '=', 'item_variants.menu_item_id')->where('menu_items.sku', 'BEV-TEA')->value('item_variants.id'),
        DB::connection('tenant')->table('menu_items')->where('sku', 'BEV-TEA')->value('id'),
    ]);
    $auth = fn () => ['X-Tenant' => $other->slug, 'Authorization' => "Bearer {$mgr}"];
    app('auth')->forgetGuards();
    $this->json('POST', "/api/v1/branches/{$ob}/orders", ['order_type' => 'dine_in', 'table_id' => $ot, 'guest_count' => 1, 'lines' => [['item_variant_id' => $ov, 'quantity' => 1]]], $auth())->assertCreated();
    app('auth')->forgetGuards();
    $otok = $this->json('POST', "/api/v1/branches/{$ob}/qr/tokens", ['table_id' => $ot], $auth())->assertSuccessful()->json('data.token');
    $inOther(fn () => DB::connection('tenant')->table('branches')->where('id', $ob)->update(['qr_requires_approval' => true]));
    $s = ($this->pub)('GET', '/'.rawurlencode($otok), [], null, [], '10.0.9.1', $other->slug)->assertOk()->getCookie('rms_qr', false)->getValue();
    ($this->pub)('POST', '/'.rawurlencode($otok).'/orders', ['submit_id' => ($this->uuid)(), 'lines' => [['menu_item_id' => $oi, 'variant_id' => $ov, 'modifier_ids' => [], 'qty' => 1]]], $s, [], '10.0.9.1', $other->slug)->assertSuccessful();

    $pending = fn (Closure $in) => $in(fn () => DB::connection('tenant')->table('order_lines')->join('orders', 'orders.id', '=', 'order_lines.order_id')
        ->where('order_lines.source', 'qr')->whereNull('order_lines.approved_at')->whereNull('order_lines.deleted_at')->count());

    $this->travel(29)->minutes();
    Artisan::call('rms:qr:expire');
    expect($pending($this->in))->toBe(1)->and($pending($inOther))->toBe(1);
    $this->travel(2)->minutes();
    expect(Artisan::call('rms:qr:expire'))->toBe(0);
    expect($pending($this->in))->toBe(0)->and($pending($inOther))->toBe(0);
});
