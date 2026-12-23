<?php

use App\Modules\Kitchen\KitchenEvent;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;

require_once __DIR__.'/QrSetup.php';

/** M10b follow-ups: extra allowed origins, branch QR settings, staff broadcasts. */
beforeEach(function () {
    qrSetup($this);
    Cache::flush();
    $this->order = ($this->seat)('T1');
    $this->tok = ($this->tokenFor)('T1')['token'];
    [, $this->c] = ($this->scan)($this->tok);
});

it('accepts a POST from an origin in QR_ALLOWED_ORIGINS and still refuses others', function () {
    config(['rms.qr_allowed_origins' => ['http://localhost:5173']]);
    ($this->submit)($this->tok, $this->c, [($this->qrLine)()], null, [], ['Origin' => 'http://localhost:5173'])->assertSuccessful();
    ($this->submit)($this->tok, $this->c, [($this->qrLine)()], null, [], ['Origin' => 'http://localhost:5174'])->assertStatus(403);
    ($this->submit)($this->tok, $this->c, [($this->qrLine)()], null, [], ['Origin' => 'http://localhost:5173.evil.test'])->assertStatus(403);
    ($this->submit)($this->tok, $this->c, [($this->qrLine)()])->assertSuccessful(); // APP_URL still allowed
});

it('reads and updates branch QR settings with qr.manage only, validating the 0 to 50,000 range', function () {
    $u = "{$this->b}/qr/settings";
    ($this->req)('manager', 'GET', $u)->assertOk()->assertJsonPath('data.qr_requires_approval', true)->assertJsonPath('data.qr_max_order_value', '50000.00');
    ($this->req)('manager', 'PATCH', $u, ['qr_requires_approval' => false, 'qr_max_order_value' => '1500.50'])->assertOk()
        ->assertJsonPath('data.qr_requires_approval', false)->assertJsonPath('data.qr_max_order_value', '1500.50');
    ($this->req)('manager', 'PATCH', $u, ['qr_max_order_value' => 0])->assertOk();
    foreach ([-1, '50000.01', 'abc', '1.234'] as $bad) {
        ($this->req)('manager', 'PATCH', $u, ['qr_max_order_value' => $bad])->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    }
    ($this->req)('manager', 'PATCH', $u, ['qr_requires_approval' => 'maybe'])->assertStatus(422);
    ($this->req)('cashier', 'PATCH', $u, ['qr_requires_approval' => true])->assertForbidden();
    ($this->req)('kandy.manager', 'GET', $u)->assertForbidden();
    ($this->req)('manager', 'GET', $this->b)->assertOk()->assertJsonPath('data.qr_requires_approval', false)->assertJsonPath('data.qr_max_order_value', '0.00');
});

it('broadcasts new QR orders and service requests on the branch kitchen channel with the tenant id', function () {
    Event::fake([KitchenEvent::class]);
    ($this->submit)($this->tok, $this->c, [($this->qrLine)()])->assertSuccessful();
    ($this->pub)('POST', '/session/requests', ['type' => 'bill'], $this->c)->assertSuccessful();
    $events = collect(Event::dispatched(KitchenEvent::class))->map(fn ($e) => $e[0])->keyBy('name');
    $channel = 'private-tenant.'.$this->tenant->id.'.branch.'.$this->main->id.'.kitchen';
    expect($events->keys()->all())->toContain('qr.order.submitted', 'qr.request.created')
        ->and($events['qr.order.submitted']->broadcastOn()[0]->name)->toBe($channel)
        ->and(array_keys($events['qr.order.submitted']->broadcastWith()))->toBe(['qr_order_id', 'order_id', 'table_id', 'line_count', 'needs_approval'])
        ->and($events['qr.order.submitted']->broadcastWith()['needs_approval'])->toBeTrue()
        ->and(array_keys($events['qr.request.created']->broadcastWith()))->toBe(['id', 'type', 'table_id']);
});
