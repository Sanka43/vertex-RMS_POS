<?php

use App\Modules\Menu\ItemVariant;
use App\Modules\Menu\MenuItem;

require_once __DIR__.'/../M4/Setup.php';

/** M4 setup plus kitchen helpers for MAIN: open an order, send it, list tickets, add a station. */
function m5Setup(object $t): void
{
    m4Setup($t);
    $t->b = "/branches/{$t->main->id}";
    $t->ids += ($t->in)(fn () => [
        'cheeseKottu' => ItemVariant::query()->where('name', 'Regular')->whereHas('item', fn ($q) => $q->where('sku', 'KOT-CHS'))->value('id'),
        'limeJuice' => ItemVariant::query()->where('name', 'Regular')->whereHas('item', fn ($q) => $q->where('sku', 'BEV-LIME'))->value('id'),
        'cheeseItem' => MenuItem::query()->where('sku', 'KOT-CHS')->value('id'),
        'limeItem' => MenuItem::query()->where('sku', 'BEV-LIME')->value('id'),
    ]);
    $t->line = fn (string $key, int $qty = 1) => ['item_variant_id' => $t->ids[$key], 'quantity' => $qty]
        + ($key === 'cheeseKottu' ? ['modifier_option_ids' => [$t->ids['mild']]] : []);
    $t->open = fn (array $lines, string $type = 'takeaway') => ($t->req)('cashier', 'POST', "{$t->b}/orders",
        ['order_type' => $type, 'lines' => $lines] + ($type === 'dine_in' ? ['table_id' => $t->ids['T1']] : []))->assertCreated()->json('data');
    $t->send = fn (array $order, string $who = 'cashier', array $extra = []) => ($t->req)($who, 'POST', "{$t->b}/orders/{$order['id']}/send",
        ['version' => $order['version']] + $extra);
    $t->order = fn (string $id) => ($t->req)('cashier', 'GET', "{$t->b}/orders/{$id}")->assertOk()->json('data');
    $t->tickets = fn (string $query = '') => ($t->req)('kitchen', 'GET', "{$t->b}/kitchen/tickets{$query}")->assertOk();
    $t->station = fn (string $name, string $code) => ($t->req)('manager', 'POST', "{$t->b}/kitchen/stations",
        ['name' => $name, 'station_code' => $code])->assertCreated()->json('data');
}
