<?php

use App\Modules\Inventory\StockMovement;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../M4/Setup.php';

/** M7: the M4 demo tenant plus stock helpers (manager of MAIN creates items, links and opening stock through the API). */
function m7Setup(object $t): void
{
    m4Setup($t);
    $t->b = "/branches/{$t->main->id}";
    $t->unitId = fn (string $abbr) => ($t->in)(fn () => DB::connection('tenant')->table('units_of_measure')->where('abbreviation', $abbr)->value('id'));
    /** Create a stock item as manager; returns its id. */
    $t->stockItem = fn (string $code, string $abbr = 'bottle', array $extra = []) => ($t->req)('manager', 'POST', '/inventory/items',
        $extra + ['branch_id' => $t->main->id, 'item_code' => $code, 'name' => $code, 'base_unit_id' => ($t->unitId)($abbr)])->assertCreated()->json('data.id');
    $t->link = fn (string $menuItem, array $links) => ($t->req)('manager', 'PUT', "/menu-items/{$menuItem}/stock-links",
        ['branch_id' => $t->main->id, 'links' => array_map(fn ($id, $q) => ['inventory_item_id' => $id, 'quantity_per_sale' => $q], array_keys($links), $links)])->assertOk();
    $t->opening = fn (string $item, string $qty, ?string $branch = null) => ($t->req)('manager', 'POST', '/branches/'.($branch ?? $t->main->id).'/stock/opening',
        ['reason' => 'Opening count', 'items' => [['inventory_item_id' => $item, 'quantity_after' => $qty]]])->assertCreated();
    $t->onHand = fn (string $item, ?string $branch = null) => ($t->in)(fn () => (string) (DB::connection('tenant')->table('stock_balances')
        ->where('inventory_item_id', $item)->where('branch_id', $branch ?? $t->main->id)->value('quantity_on_hand') ?? '0.000'));
    $t->ledgerSum = fn (string $item) => ($t->in)(fn () => number_format((float) StockMovement::query()->where('inventory_item_id', $item)
        ->where('branch_id', $t->main->id)->sum('quantity'), 3, '.', ''));
    /** Create, bill and fully pay an order online; returns [order, bill]. */
    $t->paid = function (array $lines) use ($t) {
        [$o, $bill] = ($t->billed)(['order_type' => 'takeaway', 'lines' => $lines]);
        ($t->req)('cashier', 'POST', "{$t->b}/bills/{$bill['id']}/payments", ['version' => $o['version'] + 1,
            'payments' => [['method' => 'cash', 'amount' => $bill['grand_total']]]], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();

        return [$o, $bill];
    };
}
