<?php

use App\Modules\Business\TaxProfile;
use App\Modules\Menu\ItemVariant;
use App\Modules\Menu\MenuItem;
use App\Modules\Menu\ModifierOption;
use App\Modules\Tables\DiningTable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../M3/Setup.php';

/** M3 demo tenant plus ids the POS tests use and a request helper that can send extra headers. */
function m4Setup(object $t, bool $openShifts = true): void
{
    m3Setup($t, $openShifts);
    $t->ids = ($t->in)(function () use ($t) {
        $variant = fn (string $sku, string $name) => ItemVariant::query()->where('name', $name)
            ->whereHas('item', fn ($q) => $q->where('sku', $sku))->value('id');
        $table = fn ($branch, string $code) => DiningTable::query()->where('branch_id', $branch->id)->where('code', $code)->value('id');

        return [
            'kottu' => $variant('KOT-CHK', 'Regular'), 'kottuLarge' => $variant('KOT-CHK', 'Large'), 'tea' => $variant('BEV-TEA', 'Regular'),
            'kottuItem' => MenuItem::query()->where('sku', 'KOT-CHK')->value('id'), 'teaItem' => MenuItem::query()->where('sku', 'BEV-TEA')->value('id'),
            'mild' => ModifierOption::query()->where('name', 'Mild')->value('id'), 'egg' => ModifierOption::query()->where('name', 'Extra egg')->value('id'),
            'cheese' => ModifierOption::query()->where('name', 'Extra cheese')->value('id'),
            'T1' => $table($t->main, 'T1'), 'T2' => $table($t->main, 'T2'), 'T3' => $table($t->main, 'T3'), 'K1' => $table($t->kandy, 'K1'),
            'sc' => TaxProfile::query()->where('branch_id', $t->main->id)->where('tax_type', 'service_charge')->value('id'),
        ];
    });
    $t->req = function (string $who, string $method, string $uri, array $body = [], array $headers = []) use ($t) {
        ($t->as)($who); // logs in once
        app('auth')->forgetGuards();

        return $t->json($method, "/api/v1{$uri}", $body, ['X-Tenant' => $t->tenant->slug, 'Authorization' => 'Bearer '.$t->tokens[$who]] + $headers);
    };
    $t->kottuLine = fn (int $qty = 2, array $extra = []) => ['item_variant_id' => $t->ids['kottu'], 'quantity' => $qty,
        'modifier_option_ids' => [$t->ids['mild'], $t->ids['egg'], ...$extra]];
    $t->teaLine = fn (int $qty = 1) => ['item_variant_id' => $t->ids['tea'], 'quantity' => $qty];
    $t->linkTax = fn (string $itemId, string $profileId) => ($t->in)(fn () => DB::connection('tenant')->table('menu_item_tax_profiles')
        ->insert(['branch_id' => $t->main->id, 'menu_item_id' => $itemId, 'tax_profile_id' => $profileId]));
    $t->unlinkTaxes = fn (string $itemId) => ($t->in)(fn () => DB::connection('tenant')->table('menu_item_tax_profiles')
        ->where('branch_id', $t->main->id)->where('menu_item_id', $itemId)->delete());
    /** Create, bill and return [order, bill] json for MAIN. */
    $t->billed = function (array $order, string $who = 'cashier') use ($t) {
        $o = ($t->req)($who, 'POST', "/branches/{$t->main->id}/orders", $order)->assertCreated()->json('data');
        $b = ($t->req)($who, 'POST', "/branches/{$t->main->id}/orders/{$o['id']}/bill", ['version' => $o['version']])->assertCreated()->json('data');

        return [$o, $b];
    };
    $t->uuid = fn () => (string) Str::uuid();
}
