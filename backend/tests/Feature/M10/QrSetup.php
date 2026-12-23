<?php

use App\Core\Tenant\TenantManager;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/../M4/Setup.php';

/*
 * M10b QR contract used by the tests (docs/m10b-security.md, docs/m10-spec.md §4 "Public API").
 * Every route, field and table name the tests assume lives here, so aligning with the build is a one-file change.
 *   Staff:  POST /api/v1/branches/{b}/qr/tokens {table_id}          -> data.token (plain, shown once), data.id
 *           POST /api/v1/branches/{b}/qr/tokens/{id}/rotate          -> data.token
 *           POST /api/v1/branches/{b}/qr/inbox/{order_line}/approve  |  /reject {reason}
 *   Public: GET  /api/public/qr/{token}                 (menu; first scan sets cookie rms_qr)
 *           POST /api/public/qr/{token}/orders          {submit_id, lines[{menu_item_id, variant_id, modifier_ids, qty, note}], note}
 *           GET  /api/public/qr/session/orders
 *           POST /api/public/qr/session/requests        {type: waiter|bill}
 *   Branch columns: qr_requires_approval, qr_max_order_value. Tables: qr_tokens, qr_sessions, order_lines.approved_at.
 *   Expiry command: rms:qr:expire (loops tenants).
 */
function qrSetup(object $t): void
{
    m4Setup($t);
    $t->b = "/branches/{$t->main->id}";
    $t->origin = rtrim((string) config('app.url'), '/');
    $t->cookie = null;

    $t->tokenFor = fn (string $table, string $who = 'manager') => ($t->req)($who, 'POST', "{$t->b}/qr/tokens", ['table_id' => $t->ids[$table]])
        ->assertSuccessful()->json('data');
    $t->seat = fn (string $table) => ($t->req)('cashier', 'POST', "{$t->b}/orders",
        ['order_type' => 'dine_in', 'table_id' => $t->ids[$table], 'guest_count' => 2, 'lines' => [($t->teaLine)()]])->assertCreated()->json('data');
    $t->branchSet = fn (array $cols) => ($t->in)(fn () => DB::connection('tenant')->table('branches')->where('id', $t->main->id)->update($cols));

    /** Public request: no bearer token. $cookie null = no session cookie; ip varies the limiter key. */
    $t->pub = function (string $method, string $uri, array $body = [], ?string $cookie = null, array $headers = [], string $ip = '10.0.0.1', ?string $slug = null) use ($t): TestResponse {
        app('auth')->forgetGuards();
        $h = ['X-Tenant' => $slug ?? $t->tenant->slug] + ($method === 'GET' ? [] : ['Origin' => $t->origin]);
        $req = $t->withServerVariables(['REMOTE_ADDR' => $ip])->withCredentials(); // json() drops cookies without it
        if ($cookie !== null) {
            $req = $req->withUnencryptedCookie('rms_qr', $cookie);
        } else {
            (function () {
                $this->unencryptedCookies = [];
                $this->defaultCookies = [];
            })->call($req); // Laravel has no withoutCookie()
        }

        return $req->json($method, "/api/public/qr{$uri}", $body, array_merge($h, $headers));
    };
    /** Scan: returns [response, session cookie value]. */
    $t->scan = function (string $token, string $ip = '10.0.0.1') use ($t): array {
        $r = ($t->pub)('GET', '/'.rawurlencode($token), [], null, [], $ip);

        return [$r, $r->getCookie('rms_qr', false)?->getValue()];
    };
    $t->qrLine = fn (int $qty = 1, array $extra = []) => ['menu_item_id' => $t->ids['teaItem'], 'variant_id' => $t->ids['tea'], 'modifier_ids' => [], 'qty' => $qty] + $extra;
    $t->submit = fn (string $token, ?string $cookie, array $lines, ?string $submitId = null, array $extra = [], array $headers = []) => ($t->pub)('POST', '/'.rawurlencode($token).'/orders',
        ['submit_id' => $submitId ?? ($t->uuid)(), 'lines' => $lines] + $extra, $cookie, $headers);
    $t->qrLines = fn (?string $orderId = null) => ($t->in)(fn () => DB::connection('tenant')->table('order_lines')
        ->join('orders', 'orders.id', '=', 'order_lines.order_id')->where('order_lines.source', 'qr')
        ->when($orderId, fn ($q) => $q->where('orders.id', $orderId))->select('order_lines.*')->get());
    $t->sessionCount = fn () => ($t->in)(fn () => DB::connection('tenant')->table('qr_sessions')->count());
}

/** Second demo tenant for cross-tenant checks. Returns [tenant, runInTenant]. */
function qrSecondTenant(object $t): array
{
    $other = $t->newTenant('Other Cafe');
    expect(Artisan::call('rms:demo', ['--slug' => $other->slug]))->toBe(0);

    return [$other, fn (Closure $fn) => app(TenantManager::class)->run($other, $fn)];
}
