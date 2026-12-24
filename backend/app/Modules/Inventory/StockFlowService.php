<?php

namespace App\Modules\Inventory;

use App\Core\Audit\Audit;
use App\Core\Http\RuleViolation;
use App\Modules\Business\Branch;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * M11d inventory+ (docs/m11-spec.md decision 5, slice d): transfers, production records, batch expiry, theoretical vs actual
 * usage and the movement report. Callers run writes inside one tenant transaction.
 *
 * Transfers: within a branch they post at once (transfer_out + transfer_in). Between branches the sender posts transfer_out
 * (status in_transit) and the receiving branch posts transfer_in on receipt; cancelling an in-transit transfer puts the
 * stock back into the source store. Stock moves at the source store's average cost, which re-averages the destination.
 */
class StockFlowService
{
    public function __construct(private InventoryService $inventory, private RecipeService $recipes) {}

    private static function db()
    {
        return InventoryService::db();
    }

    /**
     * Validated item lines keyed and sorted by item id: [item, qty, unit_id, base_qty].
     *
     * @param  list<array{inventory_item_id:string, quantity:mixed, unit_id?:?string}>  $lines
     */
    private function lines(string $businessId, array $lines): array
    {
        $known = InventoryItem::query()->where('business_id', $businessId)->whereIn('id', array_column($lines, 'inventory_item_id'))->get()->keyBy('id');
        $rows = [];
        foreach ($lines as $in) {
            $item = $known->get($in['inventory_item_id']) ?? throw new RuleViolation('item_not_found', 'A stock item is not in this business.', 422);
            if ($item->status !== 'active') {
                throw new RuleViolation('item_inactive', "\"{$item->name}\" is inactive.");
            }
            $base = InventoryService::toBase($item, $in['unit_id'] ?? null, $in['quantity']);
            if (! $base->isPositive()) {
                throw new RuleViolation('quantity_invalid', "Quantity for \"{$item->name}\" is too small.");
            }
            $rows[$item->id] = [$item, InventoryService::qty($in['quantity']), $in['unit_id'] ?? $item->base_unit_id, $base];
        }
        ksort($rows);

        return $rows;
    }

    // ---- Transfers ----

    public function transfer(Branch $from, string $fromLocation, Branch $to, string $toLocation, ?string $note, array $items, string $userId): StockTransfer
    {
        if ($fromLocation === $toLocation) {
            throw new RuleViolation('transfer_same_store', 'Choose a different store to transfer to.', 422);
        }
        $rows = $this->lines($from->business_id, $items);
        $internal = $from->id === $to->id;
        // Lock every balance row both stores touch in one fixed (location, item) order so opposite transfers can't deadlock (L1),
        // then refuse if the source is short (M2).
        $locks = [];
        foreach ($rows as [$item]) {
            $locks[] = [$fromLocation, $item->id, $from->id];
            if ($internal) {
                $locks[] = [$toLocation, $item->id, $to->id];
            }
        }
        usort($locks, fn ($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        $onHand = [];
        foreach ($locks as [$loc, $itemId, $branchId]) {
            $onHand[$loc.'|'.$itemId] = $this->inventory->lockBalance($from->business_id, $branchId, $loc, $itemId);
        }
        foreach ($rows as [$item, $qty, $unitId, $base]) {
            InventoryService::requireOnHand($onHand[$fromLocation.'|'.$item->id], $base, $item->name);
        }
        $t = StockTransfer::create(['business_id' => $from->business_id, 'from_branch_id' => $from->id, 'from_location_id' => $fromLocation,
            'to_branch_id' => $to->id, 'to_location_id' => $toLocation, 'transfer_number' => InventoryService::nextNumber($from->id, 'transfer', 'TRF'),
            'status' => $internal ? 'received' : 'in_transit', 'note' => $note ? trim($note) : null, 'created_by' => $userId]
            + ($internal ? ['received_by' => $userId, 'received_at' => now()] : []));
        $total = BigDecimal::zero();
        foreach ($rows as [$item, $qty, $unitId, $base]) {
            $cost = InventoryService::unitCost($item, $fromLocation)->toScale(4, RoundingMode::HalfUp);
            self::db()->table('stock_transfer_items')->insert(['id' => (string) Str::uuid7(), 'stock_transfer_id' => $t->id, 'inventory_item_id' => $item->id,
                'quantity' => (string) $qty, 'unit_id' => $unitId, 'base_quantity' => (string) $base, 'base_unit_cost' => (string) $cost, 'created_at' => now()]);
            $this->inventory->move($from->business_id, $from->id, $fromLocation, $item->id, $base->negated(), 'transfer_out', 'stock_transfer', $t->id, $t->transfer_number, $userId, null, $cost);
            if ($internal) {
                $this->inventory->move($to->business_id, $to->id, $toLocation, $item->id, $base, 'transfer_in', 'stock_transfer', $t->id, $t->transfer_number, $userId, null, $cost);
            }
            $total = $total->plus($base->multipliedBy($cost));
        }
        $t->update(['total_cost' => (string) $total->toScale(2, RoundingMode::HalfUp)]);
        Audit::record('inventory.transfer_sent', $t, null, ['transfer_number' => $t->transfer_number, 'status' => $t->status, 'to_branch_id' => $to->id,
            'from_location_id' => $fromLocation, 'to_location_id' => $toLocation, 'items' => count($rows), 'total_cost' => $t->total_cost], $from->id);
        if ($internal) {
            Audit::record('inventory.transfer_received', $t, ['status' => 'in_transit'], ['status' => 'received'], $to->id);
        }

        return $t;
    }

    public static function lockTransfer(Branch $branch, string $id): StockTransfer
    {
        return StockTransfer::query()->where(fn ($q) => $q->where('from_branch_id', $branch->id)->orWhere('to_branch_id', $branch->id))
            ->lockForUpdate()->find($id) ?? throw new RuleViolation('transfer_not_found', 'Transfer not found.', 404);
    }

    /** Receive an in-transit transfer at the destination branch: transfer_in at the sent cost, in full (no partial receipt). */
    public function receiveTransfer(Branch $branch, StockTransfer $t, string $userId): StockTransfer
    {
        if ($t->to_branch_id !== $branch->id) {
            throw new RuleViolation('transfer_not_found', 'Transfer not found.', 404);
        }
        if ($t->status !== 'in_transit') {
            throw new RuleViolation('transfer_not_in_transit', "This transfer is already {$t->status}.", 409);
        }
        if (! self::db()->table('inventory_locations')->where('id', $t->to_location_id)->where('branch_id', $branch->id)->where('status', 'active')->exists()) {
            throw new RuleViolation('location_inactive', 'The receiving store is no longer active. Reactivate it, or cancel the transfer from the sending branch.', 409);
        }
        foreach (self::db()->table('stock_transfer_items')->where('stock_transfer_id', $t->id)->orderBy('inventory_item_id')->get() as $l) {
            $this->inventory->move($t->business_id, $branch->id, $t->to_location_id, $l->inventory_item_id, InventoryService::qty($l->base_quantity), 'transfer_in',
                'stock_transfer', $t->id, $t->transfer_number, $userId, null, BigDecimal::of((string) $l->base_unit_cost));
        }
        $t->update(['status' => 'received', 'received_by' => $userId, 'received_at' => now()]);
        Audit::record('inventory.transfer_received', $t, ['status' => 'in_transit'], ['status' => 'received'], $branch->id);

        return $t;
    }

    /** Cancel an in-transit transfer from the sending branch: transfer_in back into the source store at the sent cost. */
    public function cancelTransfer(Branch $branch, StockTransfer $t, string $userId): StockTransfer
    {
        if ($t->from_branch_id !== $branch->id) {
            throw new RuleViolation('transfer_not_found', 'Transfer not found.', 404);
        }
        if ($t->status !== 'in_transit') {
            throw new RuleViolation('transfer_not_in_transit', "This transfer is already {$t->status}.", 409);
        }
        foreach (self::db()->table('stock_transfer_items')->where('stock_transfer_id', $t->id)->orderBy('inventory_item_id')->get() as $l) {
            $this->inventory->move($t->business_id, $branch->id, $t->from_location_id, $l->inventory_item_id, InventoryService::qty($l->base_quantity), 'transfer_in',
                'stock_transfer', $t->id, $t->transfer_number.' cancelled', $userId, null, BigDecimal::of((string) $l->base_unit_cost));
        }
        $t->update(['status' => 'cancelled', 'cancelled_by' => $userId, 'cancelled_at' => now()]);
        Audit::record('inventory.transfer_cancelled', $t, ['status' => 'in_transit'], ['status' => 'cancelled'], $branch->id);

        return $t;
    }

    // ---- Production ----

    /**
     * Produce $quantity (output item base units) of an active prep recipe with an output item: one negative `production` movement
     * per input at the store's average cost, one positive `production` movement for the output at total input cost / quantity.
     */
    public function produce(Branch $branch, string $locationId, object $recipe, BigDecimal $quantity, ?string $note, string $userId): ProductionRecord
    {
        if ($recipe->kind !== 'prep' || $recipe->status !== 'active') {
            throw new RuleViolation('recipe_not_active', 'Only an active prep recipe can be produced.', 409);
        }
        if (! $recipe->output_item_id) {
            throw new RuleViolation('recipe_no_output', 'Set the stock item this prep recipe makes before recording production.', 422);
        }
        $output = InventoryItem::query()->findOrFail($recipe->output_item_id);
        if ($output->status !== 'active') {
            throw new RuleViolation('item_inactive', "\"{$output->name}\" is inactive.");
        }
        $inputs = $this->recipes->usageForRecipe($recipe, $quantity);
        if (isset($inputs[$output->id])) {
            throw new RuleViolation('recipe_cycle', 'A recipe cannot use the item it makes.', 422);
        }
        if (! $inputs) {
            throw new RuleViolation('recipe_empty', 'This recipe has no active ingredients.', 422);
        }
        $items = InventoryItem::query()->whereIn('id', array_keys($inputs))->get()->keyBy('id');
        $total = BigDecimal::zero();
        $costs = [];
        foreach ($inputs as $itemId => $q) { // lock in item order, then price at the locked average
            InventoryService::requireOnHand($this->inventory->lockBalance($branch->business_id, $branch->id, $locationId, $itemId), $q, $items[$itemId]->name);
            $costs[$itemId] = InventoryService::unitCost($items[$itemId], $locationId)->toScale(4, RoundingMode::HalfUp);
            $total = $total->plus($q->multipliedBy($costs[$itemId]));
        }
        $unit = $total->dividedBy($quantity, 4, RoundingMode::HalfUp);
        $rec = ProductionRecord::create(['business_id' => $branch->business_id, 'branch_id' => $branch->id, 'location_id' => $locationId,
            'production_number' => InventoryService::nextNumber($branch->id, 'production', 'PRD'), 'recipe_id' => $recipe->id, 'output_item_id' => $output->id,
            'output_quantity' => (string) $quantity, 'total_cost' => (string) $total->toScale(2, RoundingMode::HalfUp), 'output_unit_cost' => (string) $unit,
            'note' => $note ? trim($note) : null, 'created_by' => $userId]);
        $lines = [];
        foreach ($inputs as $itemId => $q) {
            $lines[] = ['id' => (string) Str::uuid7(), 'production_record_id' => $rec->id, 'inventory_item_id' => $itemId, 'base_quantity' => (string) $q,
                'base_unit_cost' => (string) $costs[$itemId], 'line_cost' => (string) $q->multipliedBy($costs[$itemId])->toScale(2, RoundingMode::HalfUp)];
            $this->inventory->move($branch->business_id, $branch->id, $locationId, $itemId, $q->negated(), 'production', 'production', $rec->id, $rec->production_number, $userId, null, $costs[$itemId]);
        }
        self::db()->table('production_record_inputs')->insert($lines);
        $this->inventory->move($branch->business_id, $branch->id, $locationId, $output->id, $quantity, 'production', 'production', $rec->id, $rec->production_number, $userId, null, $unit);
        Audit::record('inventory.produced', $rec, null, ['production_number' => $rec->production_number, 'recipe_id' => $recipe->id, 'output_item_id' => $output->id,
            'output_quantity' => (string) $quantity, 'total_cost' => $rec->total_cost, 'inputs' => count($lines), 'location_id' => $locationId], $branch->id);

        return $rec;
    }

    // ---- Reports ----

    /** [from, to) instants for an inclusive date range of local dates in the branch time zone; default this month to today. */
    public static function range(?string $from, ?string $to, string $tz): array
    {
        $today = now($tz);
        $start = Carbon::parse($from ?? $today->copy()->startOfMonth()->toDateString(), $tz)->startOfDay();
        $end = Carbon::parse($to ?? $today->toDateString(), $tz)->addDay()->startOfDay();

        return [$start, $end];
    }

    /**
     * Batches by expiry for one store: GRN lines with an expiry date. On-hand is assumed to be the newest receipts
     * (first in, first out), so a batch's estimated remaining = what is left of on-hand after newer batches, capped at its
     * received minus returned quantity. Lists batches expiring by today + $days (already expired included) with remaining > 0.
     */
    public function expiring(Branch $branch, string $locationId, int $days): array
    {
        $lines = self::db()->table('goods_receipt_items as l')->join('goods_receipts as g', 'g.id', '=', 'l.goods_receipt_id')
            ->join('inventory_items as i', 'i.id', '=', 'l.inventory_item_id')->join('units_of_measure as u', 'u.id', '=', 'i.base_unit_id')
            ->where('g.location_id', $locationId)->orderBy('l.inventory_item_id')->orderByDesc('g.created_at')->orderByDesc('l.id')
            ->get(['l.id', 'l.inventory_item_id', 'i.name', 'u.abbreviation as unit', 'l.batch_number', 'l.expiry_date', 'l.base_quantity',
                'g.id as goods_receipt_id', 'g.receipt_number', 'g.received_date']);
        $returned = self::db()->table('supplier_return_items as i')->join('supplier_returns as r', 'r.id', '=', 'i.supplier_return_id')
            ->whereNotNull('r.goods_receipt_id')->where('r.location_id', $locationId)
            ->selectRaw("r.goods_receipt_id || ':' || i.inventory_item_id as k, SUM(i.base_quantity) as q")->groupBy('r.goods_receipt_id', 'i.inventory_item_id')->pluck('q', 'k');
        $onHand = self::db()->table('stock_balances')->where('location_id', $locationId)->pluck('quantity_on_hand', 'inventory_item_id');
        $limit = now()->startOfDay()->addDays($days);
        $out = [];
        $left = [];
        foreach ($lines as $l) {
            $left[$l->inventory_item_id] ??= InventoryService::qty($onHand[$l->inventory_item_id] ?? 0);
            $got = InventoryService::qty($l->base_quantity)->minus(InventoryService::qty($returned[$l->goods_receipt_id.':'.$l->inventory_item_id] ?? 0));
            $take = $left[$l->inventory_item_id]->isLessThan($got) ? $left[$l->inventory_item_id] : $got;
            $take = $take->isNegative() ? BigDecimal::zero()->toScale(3) : $take;
            $left[$l->inventory_item_id] = $left[$l->inventory_item_id]->minus($take);
            if ($l->expiry_date === null || ! $take->isPositive() || Carbon::parse($l->expiry_date)->gt($limit)) {
                continue;
            }
            $exp = Carbon::parse($l->expiry_date);
            $out[] = ['goods_receipt_item_id' => $l->id, 'inventory_item_id' => $l->inventory_item_id, 'name' => $l->name, 'unit' => $l->unit,
                'batch_number' => $l->batch_number, 'expiry_date' => $exp->toDateString(), 'days_left' => (int) now()->startOfDay()->diffInDays($exp, false),
                'expired' => $exp->lt(now()->startOfDay()), 'goods_receipt_id' => $l->goods_receipt_id, 'receipt_number' => $l->receipt_number,
                'received_base_quantity' => (string) $got, 'estimated_remaining' => (string) $take];
        }
        usort($out, fn ($a, $b) => [$a['expiry_date'], $a['name']] <=> [$b['expiry_date'], $b['name']]);

        return $out;
    }

    /** Signed movement sums per item and type in [$start, $end) for a branch (optionally one store). */
    private function sums(Branch $branch, ?string $locationId, Carbon $start, Carbon $end)
    {
        return self::db()->table('stock_movements')->where('branch_id', $branch->id)->when($locationId, fn ($q, $l) => $q->where('location_id', $l))
            ->where('created_at', '>=', $start)->where('created_at', '<', $end)
            ->selectRaw('inventory_item_id, movement_type, SUM(quantity) AS q, SUM(CASE WHEN quantity < 0 THEN quantity ELSE 0 END) AS neg,
                SUM(CASE WHEN quantity > 0 THEN quantity ELSE 0 END) AS pos')
            ->groupBy('inventory_item_id', 'movement_type')->get();
    }

    private static function itemInfo(array $ids)
    {
        return self::db()->table('inventory_items as i')->join('units_of_measure as u', 'u.id', '=', 'i.base_unit_id')->whereIn('i.id', $ids)
            ->get(['i.id', 'i.item_code', 'i.name', 'u.abbreviation as unit'])->keyBy('id');
    }

    /**
     * Theoretical vs actual usage. Theoretical = what recipes/links say was used: sales net of refund restocks plus production
     * inputs. Actual = theoretical + wastage + count variances + manual adjustments (the unexplained or recorded losses), which
     * equals opening + stock in − closing. Values at the branch's current cost per base unit.
     */
    public function usageVariance(Branch $branch, ?string $locationId, Carbon $start, Carbon $end): array
    {
        $by = [];
        foreach ($this->sums($branch, $locationId, $start, $end) as $r) {
            $q = InventoryService::qty($r->q);
            $row = &$by[$r->inventory_item_id];
            $row ??= ['theoretical' => BigDecimal::zero(), 'wastage' => BigDecimal::zero(), 'count_variance' => BigDecimal::zero(), 'adjustment' => BigDecimal::zero()];
            match ($r->movement_type) {
                'sale', 'sale_reversal' => $row['theoretical'] = $row['theoretical']->minus($q),
                'production' => $row['theoretical'] = $row['theoretical']->minus(InventoryService::qty($r->neg)),
                'wastage', 'count_variance', 'adjustment' => $row[$r->movement_type] = $row[$r->movement_type]->minus($q),
                default => null,
            };
            unset($row);
        }
        $by = array_filter($by, fn ($r) => ! ($r['theoretical']->isZero() && $r['wastage']->isZero() && $r['count_variance']->isZero() && $r['adjustment']->isZero()));
        $info = self::itemInfo(array_keys($by));
        $costs = InventoryService::branchCosts($branch->id, array_keys($by));
        $rows = [];
        $tot = ['theoretical_value' => BigDecimal::zero(), 'actual_value' => BigDecimal::zero(), 'variance_value' => BigDecimal::zero()];
        foreach ($by as $id => $r) {
            $variance = $r['wastage']->plus($r['count_variance'])->plus($r['adjustment']);
            $actual = $r['theoretical']->plus($variance);
            $cost = $costs[$id] ?? null;
            $val = fn (BigDecimal $q) => $cost === null ? null : $q->multipliedBy($cost)->toScale(2, RoundingMode::HalfUp);
            foreach (['theoretical_value' => $r['theoretical'], 'actual_value' => $actual, 'variance_value' => $variance] as $k => $q) {
                $tot[$k] = $tot[$k]->plus($val($q) ?? BigDecimal::zero());
            }
            $rows[] = ['inventory_item_id' => $id, 'item_code' => $info[$id]->item_code, 'name' => $info[$id]->name, 'unit' => $info[$id]->unit,
                'theoretical_quantity' => (string) $r['theoretical'], 'actual_quantity' => (string) $actual, 'variance_quantity' => (string) $variance,
                'wastage_quantity' => (string) $r['wastage'], 'count_variance_quantity' => (string) $r['count_variance'], 'adjustment_quantity' => (string) $r['adjustment'],
                'variance_percent' => $r['theoretical']->isZero() ? null : (string) $variance->multipliedBy(100)->dividedBy($r['theoretical']->abs(), 2, RoundingMode::HalfUp),
                'unit_cost' => $cost === null ? null : (string) $cost, 'theoretical_value' => self::s($val($r['theoretical'])),
                'actual_value' => self::s($val($actual)), 'variance_value' => self::s($val($variance))];
        }
        usort($rows, fn ($a, $b) => BigDecimal::of((string) ($b['variance_value'] ?? 0))->compareTo((string) ($a['variance_value'] ?? 0)) ?: $a['name'] <=> $b['name']);

        return ['rows' => $rows, 'totals' => array_map(fn ($v) => (string) $v->toScale(2, RoundingMode::HalfUp), $tot)];
    }

    private static function s(?BigDecimal $v): ?string
    {
        return $v === null ? null : (string) $v;
    }

    /**
     * Movement report per item: opening (ledger sum before the range), in and out per movement type, closing, and closing value
     * at the store/branch current cost. Items with no opening and no movement in range are left out.
     */
    public function movementReport(Branch $branch, ?string $locationId, Carbon $start, Carbon $end): array
    {
        $opening = self::db()->table('stock_movements')->where('branch_id', $branch->id)->when($locationId, fn ($q, $l) => $q->where('location_id', $l))
            ->where('created_at', '<', $start)->groupBy('inventory_item_id')->selectRaw('inventory_item_id, SUM(quantity) AS q')->pluck('q', 'inventory_item_id');
        $by = [];
        foreach ($this->sums($branch, $locationId, $start, $end) as $r) {
            $by[$r->inventory_item_id][$r->movement_type] = [InventoryService::qty($r->pos), InventoryService::qty($r->neg)];
        }
        $ids = array_values(array_unique(array_merge(array_keys($by), $opening->filter(fn ($q) => ! InventoryService::qty($q)->isZero())->keys()->all())));
        $info = self::itemInfo($ids);
        $costs = InventoryService::branchCosts($branch->id, $ids);
        if ($locationId) {
            $avg = self::db()->table('stock_balances')->where('location_id', $locationId)->whereIn('inventory_item_id', $ids)->whereNotNull('avg_unit_cost')->pluck('avg_unit_cost', 'inventory_item_id');
            foreach ($avg as $id => $c) {
                $costs[$id] = BigDecimal::of((string) $c);
            }
        }
        $rows = [];
        $value = BigDecimal::zero();
        foreach ($ids as $id) {
            $open = InventoryService::qty($opening[$id] ?? 0);
            $in = BigDecimal::zero();
            $out = BigDecimal::zero();
            $types = [];
            foreach ($by[$id] ?? [] as $type => [$pos, $neg]) {
                $in = $in->plus($pos);
                $out = $out->plus($neg);
                $types[$type] = ['in' => (string) $pos, 'out' => (string) $neg->negated()];
            }
            ksort($types);
            $close = $open->plus($in)->plus($out);
            $cost = $costs[$id] ?? null;
            $cv = $cost?->multipliedBy($close)->toScale(2, RoundingMode::HalfUp);
            $value = $value->plus($cv ?? BigDecimal::zero());
            $rows[] = ['inventory_item_id' => $id, 'item_code' => $info[$id]->item_code, 'name' => $info[$id]->name, 'unit' => $info[$id]->unit,
                'opening' => (string) $open, 'in' => (string) $in, 'out' => (string) $out->negated(), 'closing' => (string) $close, 'by_type' => (object) $types,
                'unit_cost' => self::s($cost), 'closing_value' => self::s($cv)];
        }
        usort($rows, fn ($a, $b) => strcmp($a['name'], $b['name']));

        return ['rows' => $rows, 'totals' => ['closing_value' => (string) $value->toScale(2, RoundingMode::HalfUp)]];
    }
}
