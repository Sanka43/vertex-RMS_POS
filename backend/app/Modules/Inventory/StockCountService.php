<?php

namespace App\Modules\Inventory;

use App\Core\Audit\Audit;
use App\Core\Authorization\Access;
use App\Core\Http\RuleViolation;
use App\Modules\Business\Branch;
use App\Modules\Users\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Stock counts (docs/m11-spec.md §a): start snapshots system_qty per item; lines are entered in any allowed unit while draft;
 * submit freezes them; post writes one count_variance movement per non-zero variance. variance = counted − system_qty, so
 * sales and other movements between start and post are not counted as variance; the movement lands on the balance as it is
 * at post time. Post needs inventory.count.approve when Σ |variance × unit cost| exceeds branches.count_approval_threshold.
 */
class StockCountService
{
    public function __construct(private InventoryService $inventory, private Access $access) {}

    /** @param  list<string>|null  $itemIds */
    public function start(Branch $branch, string $locationId, ?array $itemIds, ?string $categoryId, ?string $note, string $userId): StockCount
    {
        $items = InventoryItem::query()->where('business_id', $branch->business_id)->where('status', 'active')
            ->when($itemIds, fn ($q) => $q->whereIn('id', $itemIds))
            ->when($categoryId, fn ($q) => $q->where('category_id', $categoryId))
            ->orderBy('id')->limit(2000)->pluck('id');
        if ($items->isEmpty()) {
            throw new RuleViolation('count_empty', 'No active stock items match this count.', 422);
        }
        $count = StockCount::create(['business_id' => $branch->business_id, 'branch_id' => $branch->id, 'location_id' => $locationId,
            'count_number' => InventoryService::nextNumber($branch->id, 'count', 'CNT'), 'status' => 'draft', 'note' => $note, 'counted_by' => $userId]);
        $balances = InventoryService::db()->table('stock_balances')->where('location_id', $locationId)->whereIn('inventory_item_id', $items)
            ->pluck('quantity_on_hand', 'inventory_item_id');
        foreach ($items as $id) {
            StockCountLine::create(['count_id' => $count->id, 'inventory_item_id' => $id, 'system_qty' => (string) InventoryService::qty($balances[$id] ?? 0)]);
        }
        Audit::record('inventory.count_started', $count, null, ['count_number' => $count->count_number, 'items' => $items->count(), 'location_id' => $locationId], $branch->id);

        return $count;
    }

    /** @param  list<array{inventory_item_id:string, counted_quantity:mixed, unit_id?:?string}>  $lines  counted_quantity null clears */
    public function saveLines(StockCount $count, array $lines): void
    {
        $this->expect($count, ['draft']);
        $existing = $count->lines()->get()->keyBy('inventory_item_id');
        $items = InventoryItem::query()->whereIn('id', array_column($lines, 'inventory_item_id'))->get()->keyBy('id');
        foreach ($lines as $in) {
            $line = $existing->get($in['inventory_item_id']) ?? throw new RuleViolation('item_not_in_count', 'A stock item is not part of this count.', 422);
            if (($in['counted_quantity'] ?? null) === null) {
                $line->update(['counted_quantity' => null, 'unit_id' => null, 'counted_qty' => null, 'variance' => null]);

                continue;
            }
            $item = $items[$line->inventory_item_id];
            $base = InventoryService::toBase($item, $in['unit_id'] ?? null, $in['counted_quantity']);
            $line->update(['counted_quantity' => (string) InventoryService::qty($in['counted_quantity']), 'unit_id' => $in['unit_id'] ?? $item->base_unit_id,
                'counted_qty' => (string) $base, 'variance' => (string) $base->minus(InventoryService::qty($line->system_qty))]);
        }
        $count->touch();
    }

    public function submit(StockCount $count): void
    {
        $this->expect($count, ['draft']);
        if (! $count->lines()->whereNotNull('counted_qty')->exists()) {
            throw new RuleViolation('count_empty', 'Enter at least one counted quantity.', 422);
        }
        $count->update(['status' => 'submitted', 'submitted_at' => now(), 'variance_value' => (string) $this->varianceValue($count)]);
        Audit::record('inventory.count_submitted', $count, ['status' => 'draft'], ['status' => 'submitted', 'variance_value' => $count->variance_value], $count->branch_id);
    }

    public function post(StockCount $count, Branch $branch, User $user): void
    {
        $count = StockCount::query()->lockForUpdate()->findOrFail($count->id);
        $this->expect($count, ['submitted']);
        $value = $this->varianceValue($count);
        if ($value->isGreaterThan(BigDecimal::of((string) $branch->count_approval_threshold))
            && ! $this->access->allows($user, 'inventory.count.approve', $branch->business_id, $branch->id)) {
            throw new RuleViolation('count_approval_required', 'This count\'s variance value needs a manager with count approval to post it.', 403);
        }
        $lines = $count->lines()->whereNotNull('variance')->where('variance', '<>', 0)->orderBy('inventory_item_id')->get();
        foreach ($lines as $line) {
            $this->inventory->move($count->business_id, $count->branch_id, $count->location_id, $line->inventory_item_id,
                InventoryService::qty($line->variance), 'count_variance', 'stock_count', $count->id, $count->count_number, $user->id);
        }
        $count->update(['status' => 'posted', 'posted_by' => $user->id, 'posted_at' => now(), 'variance_value' => (string) $value]);
        Audit::record('inventory.count_posted', $count, ['status' => 'submitted'], ['status' => 'posted', 'variance_value' => (string) $value,
            'movements' => $lines->count()], $count->branch_id);
    }

    public function cancel(StockCount $count): void
    {
        $this->expect($count, ['draft', 'submitted']);
        $old = $count->status;
        $count->update(['status' => 'cancelled', 'cancelled_at' => now()]);
        Audit::record('inventory.count_cancelled', $count, ['status' => $old], ['status' => 'cancelled'], $count->branch_id);
    }

    /** Sum of |variance × unit cost| per line (offsetting errors still count), scale 2. */
    public function varianceValue(StockCount $count): BigDecimal
    {
        $sum = BigDecimal::zero();
        $lines = $count->lines()->whereNotNull('variance')->get();
        $items = InventoryItem::query()->whereIn('id', $lines->pluck('inventory_item_id'))->get()->keyBy('id');
        foreach ($lines as $l) {
            $sum = $sum->plus(BigDecimal::of((string) $l->variance)->multipliedBy(InventoryService::unitCost($items[$l->inventory_item_id], $count->location_id))->abs());
        }

        return $sum->toScale(2, RoundingMode::HalfUp);
    }

    private function expect(StockCount $count, array $statuses): void
    {
        if (! in_array($count->status, $statuses, true)) {
            throw new RuleViolation('count_not_editable', "This count is {$count->status}.", 409);
        }
    }
}
