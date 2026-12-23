<?php

namespace App\Modules\Inventory;

use App\Core\Audit\Audit;
use App\Core\Http\RuleViolation;
use App\Modules\Business\Branch;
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

    /** Deduct qty × quantity_per_sale for every non-voided line once per order. Returns false when already applied. */
    public function deductForOrder(Order $order, string $userId): bool
    {
        $inserted = self::db()->table('inventory_sale_applications')->insertOrIgnore([
            'order_id' => $order->id, 'branch_id' => $order->branch_id, 'applied_at' => now(),
        ]);
        if ($inserted === 0) {
            return false;
        }

        $rows = self::db()->table('order_lines as l')
            ->join('menu_item_stock_links as k', 'k.menu_item_id', '=', 'l.menu_item_id')
            ->join('inventory_items as i', 'i.id', '=', 'k.inventory_item_id')
            ->where('l.order_id', $order->id)->whereNull('l.voided_at')->whereNull('l.deleted_at')->whereNotNull('l.approved_at')->where('i.status', 'active')
            ->get(['k.inventory_item_id', 'l.quantity', 'k.quantity_per_sale']);

        $totals = [];
        foreach ($rows as $r) {
            $q = BigDecimal::of($r->quantity)->multipliedBy(BigDecimal::of($r->quantity_per_sale))->toScale(self::SCALE, RoundingMode::HalfUp);
            $totals[$r->inventory_item_id] = ($totals[$r->inventory_item_id] ?? BigDecimal::zero())->plus($q);
        }
        ksort($totals); // fixed lock order across concurrent sales
        foreach ($totals as $itemId => $q) {
            if (! $q->isZero()) {
                $this->move($order->business_id, $order->branch_id, $itemId, $q->negated(), 'sale', 'order', $order->id, null, $userId);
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
        $sold = self::db()->table('stock_movements')->where('reference_type', 'order')->where('reference_id', $refund->order_id)
            ->where('movement_type', 'sale')->pluck('inventory_item_id')->all();
        $rows = self::db()->table('order_lines as l')
            ->join('menu_item_stock_links as k', 'k.menu_item_id', '=', 'l.menu_item_id')
            ->whereIn('l.id', array_keys($quantities))->whereIn('k.inventory_item_id', $sold)
            ->get(['l.id', 'k.inventory_item_id', 'k.quantity_per_sale']);

        $totals = [];
        foreach ($rows as $r) {
            $q = BigDecimal::of((string) $quantities[$r->id])->multipliedBy(BigDecimal::of($r->quantity_per_sale))->toScale(self::SCALE, RoundingMode::HalfUp);
            $totals[$r->inventory_item_id] = ($totals[$r->inventory_item_id] ?? BigDecimal::zero())->plus($q);
        }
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
                $this->move($refund->business_id, $refund->branch_id, $itemId, $q, 'sale_reversal', 'refund', $refund->id, null, $userId);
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
    public function adjust(Branch $branch, string $type, string $reason, array $items, string $userId): StockAdjustment
    {
        $ids = array_column($items, 'inventory_item_id');
        $known = InventoryItem::query()->where('business_id', $branch->business_id)->whereIn('id', $ids)->get()->keyBy('id');
        foreach ($items as $in) {
            $item = $known->get($in['inventory_item_id']) ?? throw new RuleViolation('item_not_found', 'A stock item is not in this business.', 422);
            if ($item->status !== 'active') {
                throw new RuleViolation('item_inactive', "\"{$item->name}\" is inactive.");
            }
        }
        if ($type === 'opening' && self::db()->table('stock_movements')->where('branch_id', $branch->id)->whereIn('inventory_item_id', $ids)->exists()) {
            throw new RuleViolation('opening_not_allowed', 'Opening stock is only allowed for items with no stock history in this branch.');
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
            $before = $this->lockBalance($branch->business_id, $branch->id, $in['inventory_item_id']);
            if ($type === 'opening' && self::db()->table('stock_movements')->where('branch_id', $branch->id)->where('inventory_item_id', $in['inventory_item_id'])->exists()) {
                throw new RuleViolation('opening_not_allowed', 'Opening stock is only allowed for items with no stock history in this branch.');
            }
            $after = array_key_exists('quantity_after', $in) && $in['quantity_after'] !== null
                ? self::qty($in['quantity_after']) : $before->plus(self::qty($in['delta']));
            $delta = $after->minus($before);
            if ($delta->isZero()) {
                continue;
            }
            StockAdjustmentItem::create(['adjustment_id' => $adjustment->id, 'inventory_item_id' => $in['inventory_item_id'],
                'quantity_before' => (string) $before, 'quantity_after' => (string) $after]);
            $this->move($branch->business_id, $branch->id, $in['inventory_item_id'], $delta, $type, 'stock_adjustment', $adjustment->id, $adjustment->reason, $userId, $before);
            $changed++;
        }
        if ($changed === 0) {
            throw new RuleViolation('quantity_invalid', 'No quantity changed.');
        }
        Audit::record($type === 'opening' ? 'inventory.opening' : 'inventory.adjusted', $adjustment, null,
            ['adjustment_number' => $adjustment->adjustment_number, 'reason' => $adjustment->reason, 'items' => $changed], $branch->id);

        return $adjustment;
    }

    /** Lock (creating at 0 if missing) and return the on-hand quantity. */
    private function lockBalance(string $businessId, string $branchId, string $itemId): BigDecimal
    {
        self::db()->table('stock_balances')->insertOrIgnore(['inventory_item_id' => $itemId, 'branch_id' => $branchId,
            'business_id' => $businessId, 'quantity_on_hand' => '0', 'updated_at' => now()]);
        $row = self::db()->table('stock_balances')->where('inventory_item_id', $itemId)->where('branch_id', $branchId)->lockForUpdate()->first();

        return self::qty($row->quantity_on_hand);
    }

    private function move(string $businessId, string $branchId, string $itemId, BigDecimal $qty, string $type, string $refType, string $refId,
        ?string $reason, string $userId, ?BigDecimal $before = null): void
    {
        $before ??= $this->lockBalance($businessId, $branchId, $itemId);
        StockMovement::create(['business_id' => $businessId, 'inventory_item_id' => $itemId, 'branch_id' => $branchId, 'movement_type' => $type,
            'quantity' => (string) $qty, 'reference_type' => $refType, 'reference_id' => $refId, 'reason' => $reason, 'created_by' => $userId]);
        self::db()->table('stock_balances')->where('inventory_item_id', $itemId)->where('branch_id', $branchId)
            ->update(['quantity_on_hand' => (string) $before->plus($qty), 'updated_at' => now()]);
    }

    /** Items with on-hand and low-stock state for a branch. Threshold = branch reorder_level, else minimum_stock. */
    public function stockQuery(Branch $branch)
    {
        return InventoryItem::query()->from('inventory_items as i')
            ->leftJoin('stock_balances as b', fn ($j) => $j->on('b.inventory_item_id', '=', 'i.id')->where('b.branch_id', $branch->id))
            ->leftJoin('inventory_item_branch_settings as s', fn ($j) => $j->on('s.inventory_item_id', '=', 'i.id')->where('s.branch_id', $branch->id))
            ->leftJoin('units_of_measure as u', 'u.id', '=', 'i.base_unit_id')
            ->where('i.business_id', $branch->business_id)
            ->select('i.*', 'u.abbreviation as unit', 's.reorder_quantity')
            ->selectRaw('COALESCE(b.quantity_on_hand, 0) as on_hand, COALESCE(s.reorder_level, i.minimum_stock) as reorder_level')
            ->selectRaw('('.self::LOW_SQL.') as is_low');
    }

    /** Low = at or below threshold; a zero threshold flags only negative stock (otherwise every untracked item is "low"). */
    public const LOW_SQL = "i.status = 'active' AND COALESCE(b.quantity_on_hand, 0) <= COALESCE(s.reorder_level, i.minimum_stock)
        AND (COALESCE(s.reorder_level, i.minimum_stock) > 0 OR COALESCE(b.quantity_on_hand, 0) < 0)";
}
