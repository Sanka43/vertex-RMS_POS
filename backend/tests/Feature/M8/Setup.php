<?php

use Illuminate\Support\Str;

require_once __DIR__.'/../M7/Setup.php';

/** M8: the M7 demo tenant plus POS helpers that read the current order version before acting. */
function m8Setup(object $t): void
{
    m7Setup($t);
    $t->version = fn (string $order) => ($t->req)('manager', 'GET', "{$t->b}/orders/{$order}")->assertOk()->json('data.version');
    /** Pay a bill; $payments = [[method, amount], ...]. Returns the payment response data. */
    $t->pay = fn (string $order, string $bill, array $payments, int $status = 201) => ($t->req)('cashier', 'POST', "{$t->b}/bills/{$bill}/payments", [
        'version' => ($t->version)($order),
        'payments' => array_map(fn ($p) => ['method' => $p[0], 'amount' => $p[1]] + ($p[0] === 'card' ? ['reference' => '4821'] : []), $payments),
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertStatus($status)->json('data');
    $t->refund = fn (string $order, array $lines, string $method = 'cash') => ($t->req)('manager', 'POST', "{$t->b}/orders/{$order}/refunds",
        ['method' => $method, 'reason' => 'Cold food', 'lines' => $lines])->assertCreated()->json('data');
    $t->report = fn (string $who, string $name, array $query = []) => ($t->req)($who, 'GET', "/reports/{$name}?".http_build_query($query));
}
