<?php

namespace App\Modules\Inventory;

use App\Core\Audit\Audit;
use App\Core\Http\RuleViolation;
use App\Modules\Business\Branch;
use App\Modules\Integrations\Notifier;
use App\Modules\Pos\Order;
use App\Modules\Pos\Refund;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Stock ledger and its balance projection (spec §6.9, docs/m7-spec.md + amendments).
 * Every change writes one stock_movements row and moves stock_balances in the same transaction, balance row locked first.
 */
class InventoryService
{
    public const SCALE = 3;

    public static function db(): Connection
    {
        return DB::connection('tenant');
    }

    public static function qty(mixed $v): BigDecimal
    {
        return BigDecimal::of((string) $v)->toScale(self::SCALE, RoundingMode::HalfUp);
    }

    /**
     * Called once from OrderActions::applyTotals when an order becomes paid (online pay, offline payment.cash, accepted
     * total_mismatch). Runs in a savepoint: a stock error never rolls back the payment; it is audited as
     * inventory.deduct_failed and repaired by rms:inventory:reconcile.
     */
    public function deductForOrderSafely(Order $order, string $userId): void
    {
        try {
            self::db()->transaction(fn () => $this->deductForOrder($order, $userId));
        } catch (Throwable $e) {
            report($e);
            Audit::record('inventory.deduct_failed', $order, null, ['error' => class_basename($e), 'message' => Str::limit($e->getMessage(), 200)], $order->branch_id);
        }
    }

    /** Deduct recipe or link usage for every non-voided line once per order. Returns false when already applied. */
    public function deductForOrder(Order $order, string $userId): bool
    {
        $inserted = self::db()->table('inventory_sale_applications')->insertOrIgnore([
            'order_id' => $order->id, 'branch_id' => $order->branch_id, 'applied_at' => now(),
        ]);
        if ($inserted === 0) {
            return false;
        }

        // Recipe first, else M7 stock links; combo parts deduct their own items (docs/m11-spec.md decision 7, §b).
        $lines = self::db()->table('order_lines')->where('order_id', $order->id)->whereNull('voided_at')->whereNull('deleted_at')->whereNotNull('approved_at')
            ->pluck('quantity', 'id')->all();
        $totals = app(RecipeService::class)->usageForLines($lines);
        ksort($totals); // fixed lock order across concurrent sales
        $locationId = $totals ? self::defaultLocationId($order->business_id, $order->branch_id) : null;
        foreach ($totals as $itemId => $q) {
            if (! $q->isZero()) {
                $this->move($order->business_id, $order->branch_id, $locationId, $itemId, $q->negated(), 'sale', 'order', $order->id, null, $userId);
            }
        }

        return true;
    }

    /**
     * Refund restock: $quantities = [order_line_id => refunded qty] for lines ticked "Return to stock".
     * One sale_reversal row per stock item, referencing the refund (Dax's partial unique index). Only items the sale deducted.
     */
    public function restockRefund(Refund $refund, array $quantities, string $userId): void
    {
        if (! $quantities || ! self::db()->table('inventory_sale_applications')->where('order_id', $refund->order_id)->exists()) {
            return;
        }
        // Restock into the store the sale came from.
        $soldAt = self::db()->table('stock_movements')->where('reference_type', 'order')->where('reference_id', $refund->order_id)
            ->where('movement_type', 'sale')->pluck('location_id', 'inventory_item_id')->all();
        $sold = array_keys($soldAt);
        // Same expansion as the sale (recipes, links, combo parts), only for items the sale deducted.
        $totals = array_intersect_key(app(RecipeService::class)->usageForLines($quantities), array_flip($sold));
        ksort($totals);
        // Cap at what the sale deducted minus earlier reversals: links may have changed since the sale.
        $refunds = self::db()->table('refunds')->where('order_id', $refund->order_id)->pluck('id')->all();
        foreach ($totals as $itemId => $q) {
            $deducted = self::qty(self::db()->table('stock_movements')->where('reference_type', 'order')->where('reference_id', $refund->order_id)
                ->where('inventory_item_id', $itemId)->where('movement_type', 'sale')->sum('quantity') ?? 0)->negated();
            $reversed = self::qty(self::db()->table('stock_movements')->where('reference_type', 'refund')->whereIn('reference_id', $refunds)
                ->where('inventory_item_id', $itemId)->where('movement_type', 'sale_reversal')->sum('quantity') ?? 0);
            $left = $deducted->minus($reversed);
            $q = $q->isGreaterThan($left) ? $left : $q;
            if ($q->isPositive()) {
                $this->move($refund->business_id, $refund->branch_id, $soldAt[$itemId], $itemId, $q, 'sale_reversal', 'refund', $refund->id, null, $userId);
            }
        }
        if ($totals) {
            self::db()->table('inventory_sale_applications')->where('order_id', $refund->order_id)->update(['reversed_at' => now()]);
        }
    }

    /**
     * Manual adjustment or opening stock: one stock_adjustments row, one item row and one movement per changed item.
     *
     * @param  list<array{inventory_item_id:string, quantity_after?:mixed, delta?:mixed}>  $items
     */
    public function adjust(Branch $branch, string $type, string $reason, array $items, string $userId, ?string $locationId = null): StockAdjustment
    {
        $locationId ??= self::defaultLocationId($branch->business_id, $branch->id);
        $ids = array_column($items, 'inventory_item_id');
        $known = InventoryItem::query()->where('business_id', $branch->business_id)->whereIn('id', $ids)->get()->keyBy('id');
        foreach ($items as $in) {
            $item = $known->get($in['inventory_item_id']) ?? throw new RuleViolation('item_not_found', 'A stock item is not in this business.', 422);
            if ($item->status !== 'active') {
                throw new RuleViolation('item_inactive', "\"{$item->name}\" is inactive.");
            }
        }
        if ($type === 'opening' && self::db()->table('stock_movements')->where('location_id', $locationId)->whereIn('inventory_item_id', $ids)->exists()) {
            throw new RuleViolation('opening_not_allowed', 'Opening stock is only allowed for items with no stock history in this store.');
        }

        $seq = self::db()->selectOne('INSERT INTO branch_adjustment_sequences (branch_id, last_adjustment_number) VALUES (?, 1)
            ON CONFLICT (branch_id) DO UPDATE SET last_adjustment_number = branch_adjustment_sequences.last_adjustment_number + 1
            RETURNING last_adjustment_number', [$branch->id]);
        $adjustment = StockAdjustment::create([
            'business_id' => $branch->business_id, 'branch_id' => $branch->id, 'adjustment_number' => 'ADJ-'.str_pad((string) $seq->last_adjustment_number, 6, '0', STR_PAD_LEFT),
            'adjustment_type' => $type, 'reason' => trim($reason), 'status' => 'posted', 'created_by' => $userId,
        ]);

        usort($items, fn ($a, $b) => strcmp($a['inventory_item_id'], $b['inventory_item_id']));
        $changed = 0;
        foreach ($items as $in) {
            $before = $this->lockBalance($branch->business_id, $branch->id, $locationId, $in['inventory_item_id']);
            if ($type === 'opening' && self::db()->table('stock_movements')->where('location_id', $locationId)->where('inventory_item_id', $in['inventory_item_id'])->exists()) {
                throw new RuleViolation('opening_not_allowed', 'Opening stock is only allowed for items with no stock history in this store.');
            }
            $after = array_key_exists('quantity_after', $in) && $in['quantity_after'] !== null
                ? self::qty($in['quantity_after']) : $before->plus(self::qty($in['delta']));
            $delta = $after->minus($before);
            if ($delta->isZero()) {
                continue;
            }
            StockAdjustmentItem::create(['adjustment_id' => $adjustment->id, 'inventory_item_id' => $in['inventory_item_id'],
                'quantity_before' => (string) $before, 'quantity_after' => (string) $after]);
            $this->move($branch->business_id, $branch->id, $locationId, $in['inventory_item_id'], $delta, $type, 'stock_adjustment', $adjustment->id, $adjustment->reason, $userId, $before);
            $changed++;
        }
        if ($changed === 0) {
            throw new RuleViolation('quantity_invalid', 'No quantity changed.');
        }
        Audit::record($type === 'opening' ? 'inventory.opening' : 'inventory.adjusted', $adjustment, null,
            ['adjustment_number' => $adjustment->adjustment_number, 'reason' => $adjustment->reason, 'items' => $changed, 'location_id' => $locationId], $branch->id);

        return $adjustment;
    }

    /** Lock (creating at 0 if missing) and return the on-hand quantity of one item in one store. */
    public function lockBalance(string $businessId, string $branchId, string $locationId, string $itemId): BigDecimal
    {
        self::db()->table('stock_balances')->insertOrIgnore(['inventory_item_id' => $itemId, 'location_id' => $locationId, 'branch_id' => $branchId,
            'business_id' => $businessId, 'quantity_on_hand' => '0', 'updated_at' => now()]);
        $row = self::db()->table('stock_balances')->where('inventory_item_id', $itemId)->where('location_id', $locationId)->lockForUpdate()->first();

        return self::qty($row->quantity_on_hand);
    }

    /** Refuse a deliberate stock-out document (transfer, production, supplier return) when the locked on-hand is short (M11 review M2). */
    public static function requireOnHand(BigDecimal $onHand, BigDecimal $need, string $name): void
    {
        if ($onHand->isLessThan($need)) {
            throw new RuleViolation('insufficient_stock', "Not enough \"{$name}\" in this store: {$onHand} on hand, {$need} needed.", 409);
        }
    }

    /** Movement types that bring stock in at a known cost and so move the store's weighted average (decision 5). */
    public const COSTED_IN = ['purchase', 'transfer_in', 'production'];

    /**
     * Write one ledger row and move the balance. Every movement records a base unit cost: $unitCost when given, else the
     * store's current average (else standard_cost). A positive COSTED_IN movement with a cost re-averages the store:
     * avg = (max(on_hand, 0) × prior + qty × cost) / (max(on_hand, 0) + qty), prior = store average else standard_cost;
     * with nothing on hand or no prior, avg = cost.
     */
    public function move(string $businessId, string $branchId, string $locationId, string $itemId, BigDecimal $qty, string $type, string $refType, string $refId,
        ?string $reason, string $userId, ?BigDecimal $before = null, ?BigDecimal $unitCost = null): void
    {
        $before ??= $this->lockBalance($businessId, $branchId, $locationId, $itemId);
        // Prior average: the store's, else standard_cost (stock already on hand before any costed stock-in).
        $avg = self::db()->table('stock_balances')->where('inventory_item_id', $itemId)->where('location_id', $locationId)->value('avg_unit_cost')
            ?? self::db()->table('inventory_items')->where('id', $itemId)->value('standard_cost');
        $cost = ($unitCost ?? BigDecimal::of((string) ($avg ?? '0')))->toScale(4, RoundingMode::HalfUp);
        StockMovement::create(['business_id' => $businessId, 'inventory_item_id' => $itemId, 'branch_id' => $branchId, 'location_id' => $locationId,
            'movement_type' => $type, 'quantity' => (string) $qty, 'reference_type' => $refType, 'reference_id' => $refId, 'reason' => $reason, 'created_by' => $userId,
            'unit_cost' => (string) $cost]);
        $set = ['quantity_on_hand' => (string) $before->plus($qty), 'updated_at' => now()];
        if ($unitCost !== null && $qty->isPositive() && in_array($type, self::COSTED_IN, true)) {
            $held = $before->isPositive() ? $before : BigDecimal::zero();
            $set['avg_unit_cost'] = (string) ($avg === null || $held->isZero() ? $cost
                : $held->multipliedBy(BigDecimal::of((string) $avg))->plus($qty->multipliedBy($cost))->dividedBy($held->plus($qty), 4, RoundingMode::HalfUp));
        }
        self::db()->table('stock_balances')->where('inventory_item_id', $itemId)->where('location_id', $locationId)->update($set);
        if ($qty->isNegative()) {
            $this->lowStockCheck($branchId, $itemId, $before, $before->plus($qty));
        }
    }

    /** M14b: notify (and `stock.low` webhook) once when a stock-out crosses the item's threshold, not on every sale below it. */
    private function lowStockCheck(string $branchId, string $itemId, BigDecimal $before, BigDecimal $after): void
    {
        $item = self::db()->table('inventory_items as i')
            ->leftJoin('inventory_item_branch_settings as s', fn ($j) => $j->on('s.inventory_item_id', '=', 'i.id')->where('s.branch_id', $branchId))
            ->where('i.id', $itemId)->where('i.status', 'active')->selectRaw('i.name, COALESCE(s.reorder_level, i.minimum_stock) AS level')->first();
        if (! $item) {
            return;
        }
        $level = BigDecimal::of((string) $item->level);
        $crossed = $level->isPositive() ? ($before->isGreaterThan($level) && ! $after->isGreaterThan($level)) : (! $before->isNegative() && $after->isNegative());
        if ($crossed) {
            app(Notifier::class)->event('low_stock', "Low stock: {$item->name}", "{$item->name} is down to {$after} (reorder at {$level}).",
                ['inventory_item_id' => $itemId, 'name' => $item->name, 'on_hand' => (string) $after, 'reorder_level' => (string) $level], $branchId);
        }
    }

    /** The branch's default store, created on first use for branches added after M11a (decision 2). */
    public static function defaultLocationId(string $businessId, string $branchId): string
    {
        $id = self::db()->table('inventory_locations')->where('branch_id', $branchId)->where('is_default', true)->value('id');
        if ($id) {
            return $id;
        }
        self::db()->table('inventory_locations')->insertOrIgnore(['id' => (string) Str::uuid7(), 'business_id' => $businessId, 'branch_id' => $branchId,
            'name' => 'Main store', 'is_default' => true, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

        return self::db()->table('inventory_locations')->where('branch_id', $branchId)->where('is_default', true)->value('id');
    }

    /** An active store of this branch, or the default store when $id is null. */
    public static function location(Branch $branch, ?string $id): string
    {
        if ($id === null) {
            return self::defaultLocationId($branch->business_id, $branch->id);
        }
        if (! self::db()->table('inventory_locations')->where('branch_id', $branch->id)->where('status', 'active')->where('id', $id)->exists()) {
            throw new RuleViolation('location_not_found', 'Store not found in this branch.', 422);
        }

        return $id;
    }

    /** Next per-branch document number, e.g. WST-000001 (kind: wastage, count). */
    public static function nextNumber(string $branchId, string $kind, string $prefix): string
    {
        $row = self::db()->selectOne('INSERT INTO inventory_document_sequences (branch_id, kind, last_number) VALUES (?, ?, 1)
            ON CONFLICT (branch_id, kind) DO UPDATE SET last_number = inventory_document_sequences.last_number + 1 RETURNING last_number', [$branchId, $kind]);

        return $prefix.'-'.str_pad((string) $row->last_number, 6, '0', STR_PAD_LEFT);
    }

    /**
     * Quantity in $unitId converted to the item's base unit (decision 4): base unit ×1, else the item's own unit factor,
     * else a business conversion to the base unit. Scale 3 HALF_UP. Refuses any other unit (unit_not_allowed).
     */
    public static function toBase(InventoryItem $item, ?string $unitId, mixed $quantity): BigDecimal
    {
        $q = BigDecimal::of((string) $quantity);
        if ($unitId === null || $unitId === $item->base_unit_id) {
            return $q->toScale(self::SCALE, RoundingMode::HalfUp);
        }
        $factor = self::db()->table('inventory_item_units')->where('inventory_item_id', $item->id)->where('unit_id', $unitId)->value('factor_to_base')
            ?? self::db()->table('unit_conversions')->where('business_id', $item->business_id)->where('from_unit_id', $unitId)
                ->where('to_unit_id', $item->base_unit_id)->value('factor')
            ?? throw new RuleViolation('unit_not_allowed', "This unit is not set up for \"{$item->name}\".", 422);

        return $q->multipliedBy(BigDecimal::of((string) $factor))->toScale(self::SCALE, RoundingMode::HalfUp);
    }

    /**
     * Post wastage (docs/m11-spec.md §a): one record, one item row and one negative `wastage` movement per item. Audited.
     *
     * @param  list<array{inventory_item_id:string, quantity:mixed, unit_id?:?string}>  $items
     */
    public function wastage(Branch $branch, string $locationId, string $reason, ?string $note, array $items, string $userId): WastageRecord
    {
        $note = $note === null ? null : trim($note);
        if ($reason === 'other' && mb_strlen((string) $note) < 3) {
            throw new RuleViolation('reason_required', 'Describe the wastage when the reason is "other".', 422);
        }
        $known = InventoryItem::query()->where('business_id', $branch->business_id)->whereIn('id', array_column($items, 'inventory_item_id'))->get()->keyBy('id');
        $rows = [];
        foreach ($items as $in) {
            $item = $known->get($in['inventory_item_id']) ?? throw new RuleViolation('item_not_found', 'A stock item is not in this business.', 422);
            if ($item->status !== 'active') {
                throw new RuleViolation('item_inactive', "\"{$item->name}\" is inactive.");
            }
            $base = self::toBase($item, $in['unit_id'] ?? null, $in['quantity']);
            if (! $base->isPositive()) {
                throw new RuleViolation('quantity_invalid', "Quantity for \"{$item->name}\" is too small.");
            }
            $rows[$item->id] = [$item, self::qty($in['quantity']), $in['unit_id'] ?? $item->base_unit_id, $base];
        }
        ksort($rows);

        $record = WastageRecord::create(['business_id' => $branch->business_id, 'branch_id' => $branch->id, 'location_id' => $locationId,
            'wastage_number' => self::nextNumber($branch->id, 'wastage', 'WST'), 'reason' => $reason, 'note' => $note ?: null, 'created_by' => $userId]);
        foreach ($rows as [$item, $qty, $unitId, $base]) {
            WastageItem::create(['wastage_id' => $record->id, 'inventory_item_id' => $item->id, 'quantity' => (string) $qty, 'unit_id' => $unitId, 'base_quantity' => (string) $base]);
            $this->move($branch->business_id, $branch->id, $locationId, $item->id, $base->negated(), 'wastage', 'wastage', $record->id, $reason, $userId);
        }
        Audit::record('inventory.wastage', $record, null, ['wastage_number' => $record->wastage_number, 'reason' => $reason, 'items' => count($rows),
            'location_id' => $locationId], $branch->id);

        return $record;
    }

    /** Valuation cost per base unit in one store: its weighted average, else item standard_cost, else 0 (decision 5). */
    public static function unitCost(InventoryItem $item, ?string $locationId = null): BigDecimal
    {
        $avg = $locationId === null ? null
            : self::db()->table('stock_balances')->where('inventory_item_id', $item->id)->where('location_id', $locationId)->value('avg_unit_cost');

        return BigDecimal::of((string) ($avg ?? $item->standard_cost ?? '0'));
    }

    /**
     * Branch cost per base unit for each item: on-hand-weighted average of its stores' averages (stores with stock > 0),
     * else any store average, else standard_cost; null when none is known. Used by food cost and reports.
     *
     * @param  list<string>  $itemIds
     * @return array<string, ?BigDecimal>
     */
    public static function branchCosts(string $branchId, array $itemIds): array
    {
        if (! $itemIds) {
            return [];
        }
        $rows = self::db()->table('inventory_items as i')
            ->leftJoin('stock_balances as b', fn ($j) => $j->on('b.inventory_item_id', '=', 'i.id')->where('b.branch_id', $branchId)->whereNotNull('b.avg_unit_cost'))
            ->whereIn('i.id', array_values(array_unique($itemIds)))->groupBy('i.id', 'i.standard_cost')
            ->selectRaw('i.id, i.standard_cost, SUM(CASE WHEN b.quantity_on_hand > 0 THEN b.quantity_on_hand * b.avg_unit_cost END) AS val,
                SUM(CASE WHEN b.quantity_on_hand > 0 THEN b.quantity_on_hand END) AS qty, MAX(b.avg_unit_cost) AS any_avg')->get();
        $out = [];
        foreach ($rows as $r) {
            $c = $r->qty !== null && BigDecimal::of((string) $r->qty)->isPositive()
                ? BigDecimal::of((string) $r->val)->dividedBy(BigDecimal::of((string) $r->qty), 4, RoundingMode::HalfUp)
                : ($r->any_avg ?? $r->standard_cost);
            $out[$r->id] = $c === null ? null : BigDecimal::of((string) $c)->toScale(4, RoundingMode::HalfUp);
        }

        return $out;
    }

    /** Items with on-hand and low-stock state for one store of a branch (default store when $locationId is null). Threshold = branch reorder_level, else minimum_stock. */
    public function stockQuery(Branch $branch, ?string $locationId = null)
    {
        $locationId ??= self::defaultLocationId($branch->business_id, $branch->id);

        return InventoryItem::query()->from('inventory_items as i')
            ->leftJoin('stock_balances as b', fn ($j) => $j->on('b.inventory_item_id', '=', 'i.id')->where('b.location_id', $locationId))
            ->leftJoin('inventory_item_branch_settings as s', fn ($j) => $j->on('s.inventory_item_id', '=', 'i.id')->where('s.branch_id', $branch->id))
            ->leftJoin('units_of_measure as u', 'u.id', '=', 'i.base_unit_id')
            ->where('i.business_id', $branch->business_id)
            ->select('i.*', 'u.abbreviation as unit', 's.reorder_quantity', 'b.avg_unit_cost')
            ->selectRaw('COALESCE(b.quantity_on_hand, 0) as on_hand, COALESCE(s.reorder_level, i.minimum_stock) as reorder_level')
            ->selectRaw('('.self::LOW_SQL.') as is_low');
    }

    /** Low = at or below threshold; a zero threshold flags only negative stock (otherwise every untracked item is "low"). */
    public const LOW_SQL = "i.status = 'active' AND COALESCE(b.quantity_on_hand, 0) <= COALESCE(s.reorder_level, i.minimum_stock)
        AND (COALESCE(s.reorder_level, i.minimum_stock) > 0 OR COALESCE(b.quantity_on_hand, 0) < 0)";
}
