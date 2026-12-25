<?php

namespace App\Modules\Pos;

use App\Core\Audit\Audit;
use App\Core\Http\ApiResponse;
use App\Core\Http\RuleViolation;
use App\Modules\Business\Branch;
use App\Modules\Customers\LoyaltyService;
use App\Modules\Kitchen\KitchenService;
use App\Modules\Kitchen\KitchenTicket;
use App\Modules\Kitchen\KitchenTicketItem;
use App\Modules\Tables\DiningTable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * docs/m10-spec.md §2 (table transfer, merge, line moves) and §3 (hold / resume). Online only.
 * Every write locks the order(s) and checks `version` (409 order_version_conflict).
 */
class OrderMoveController
{
    public function __construct(private PosService $pos, private Presenter $present, private KitchenService $kitchen) {}

    /** §3: park an open order. Its pending lines are not sent to the kitchen and it cannot be billed until resumed. */
    public function hold(Request $request, Branch $branch, string $order): JsonResponse
    {
        $this->pos->authorize($request->user(), 'orders.manage', $branch);
        $data = $request->validate(['version' => ['required', 'integer'], 'label' => ['nullable', 'string', 'max:60']]);

        $model = PosService::db()->transaction(function () use ($request, $branch, $order, $data) {
            $model = $this->pos->lockOrder($branch, $order, $data['version']);
            $this->pos->requireStatus($model, ['open'], 'order_not_holdable', 'Only an open order can be held.');
            if ($model->held_at !== null) {
                throw new RuleViolation('order_held', 'This order is already on hold.');
            }
            $model->fill(['held_at' => now(), 'held_by' => $request->user()->id, 'hold_label' => $data['label'] ?? null]);
            $this->pos->saveOrder($model, 'held');

            return $model;
        });

        return ApiResponse::ok($this->present->order($model->refresh()), 'Order held');
    }

    /** §3: resume a held order. Nothing is sent automatically; the cashier sends or bills as usual. */
    public function resume(Request $request, Branch $branch, string $order): JsonResponse
    {
        $this->pos->authorize($request->user(), 'orders.manage', $branch);
        $data = $request->validate(['version' => ['required', 'integer']]);

        $model = PosService::db()->transaction(function () use ($branch, $order, $data) {
            $model = $this->pos->lockOrder($branch, $order, $data['version']);
            if ($model->held_at === null) {
                throw new RuleViolation('order_not_held', 'This order is not on hold.');
            }
            $model->fill(['held_at' => null, 'held_by' => null, 'hold_label' => null]);
            $this->pos->saveOrder($model, 'resumed');

            return $model;
        });

        return ApiResponse::ok($this->present->order($model->refresh()), 'Order resumed');
    }

    /** §2: move an open dine-in order to an available table. KDS tickets show the new table. */
    public function transfer(Request $request, Branch $branch, string $order): JsonResponse
    {
        $this->pos->authorize($request->user(), 'orders.manage', $branch);
        $data = $request->validate(['version' => ['required', 'integer'], 'table_id' => ['required', 'uuid']]);

        $model = PosService::db()->transaction(function () use ($branch, $order, $data) {
            $model = $this->pos->lockOrder($branch, $order, $data['version']);
            $this->pos->requireStatus($model, ['open'], 'order_not_transferable', 'Only an open (not billed) order can move table.');
            if ($model->order_type !== 'dine_in') {
                throw new RuleViolation('order_not_dine_in', 'Only a dine-in order has a table.');
            }
            if ($model->table_id === $data['table_id']) {
                throw ValidationException::withMessages(['table_id' => 'The order is already on this table.']);
            }
            $old = $model->table_id;
            $table = $this->pos->claimTable($branch, $data['table_id']);
            $model->table_id = $table->id;
            $this->pos->saveOrder($model, 'table_transferred');
            $this->releaseIfFree($old, $model->id);
            $this->retagTickets($branch, KitchenTicket::query()->where('order_id', $model->id)->pluck('id'), $model, $table->code);

            return $model;
        });

        return ApiResponse::ok($this->present->order($model->refresh()), 'Table changed');
    }

    /**
     * §2: move every line of the source orders into this order, then cancel the sources (`merged_into:<id>`).
     * Lines keep their kitchen status; nothing is re-sent. Source discounts are dropped (H3) and reported in meta.warnings.
     */
    public function merge(Request $request, Branch $branch, string $order): JsonResponse
    {
        $user = $request->user();
        $this->pos->authorize($user, 'orders.manage', $branch);
        $this->pos->authorize($user, 'orders.cancel', $branch);
        $data = $request->validate([
            'version' => ['required', 'integer'],
            'source_order_ids' => ['required', 'array', 'min:1', 'max:20'], 'source_order_ids.*' => ['uuid', 'distinct', 'not_in:'.$order],
        ]);
        $this->requireSameBranch($branch, $data['source_order_ids'], 'source_order_ids');

        [$model, $warnings] = PosService::db()->transaction(function () use ($branch, $order, $data, $user) {
            $sources = $this->lockAll($branch, $order, $data['version'], $data['source_order_ids']);
            $model = $sources->pull($order);
            foreach ([$model, ...$sources->values()] as $o) {
                $this->requireMergeable($o);
            }

            $warnings = [];
            foreach ($sources as $source) {
                $lines = OrderLine::query()->where('order_id', $source->id)->lockForUpdate()->get();
                $discounted = $lines->whereNotNull('line_discount_type');
                if ($source->discount_type !== null || $discounted->isNotEmpty()) {
                    $warnings[] = ['code' => 'discount_dropped', 'order_id' => $source->id, 'order_number' => $source->order_number,
                        'message' => "Discounts on order {$source->order_number} were removed by the merge."];
                }
                foreach ($discounted as $line) {
                    $line->forceFill(['line_discount_type' => null, 'line_discount_value' => null, 'line_discount_amount' => '0.00', 'discount_reason' => null])->save();
                }
                $this->relocate($branch, $source, $model, $lines);

                $reason = "merged_into:{$model->id}";
                $this->pos->transition($source, 'cancelled', $reason);
                $source->fill(['cancelled_at' => now(), 'cancelled_by' => $user->id, 'cancel_reason' => $reason,
                    'discount_type' => null, 'discount_value' => null, 'discount_reason' => null]);
                app(LoyaltyService::class)->release($source, $user->id); // M12a: held points go back
                $source->unsetRelation('lines');
                $this->pos->refreshTotals($branch, $source);
                $this->pos->saveOrder($source, 'cancelled');
                $this->releaseIfFree($source->table_id, $model->id);
            }

            $model->unsetRelation('lines');
            $this->pos->refreshTotals($branch, $model);
            $this->pos->saveOrder($model, 'merged');
            Audit::record('orders_merged', $model, null, ['source_order_ids' => $sources->keys()->values()->all(), 'warnings' => $warnings], $branch->id);

            return [$model, $warnings];
        });

        return ApiResponse::ok($this->present->order($model->refresh()), 'Orders merged', meta: ['warnings' => $warnings]);
    }

    /**
     * §2 (no unmerge): move some lines to another open order on the branch. Line discounts stay with the line.
     * A sent line moves with its kitchen ticket, so every line of that ticket must move together (422 ticket_split).
     */
    public function moveLines(Request $request, Branch $branch, string $order): JsonResponse
    {
        $this->pos->authorize($request->user(), 'orders.manage', $branch);
        $data = $request->validate([
            'version' => ['required', 'integer'],
            'line_ids' => ['required', 'array', 'min:1', 'max:100'], 'line_ids.*' => ['uuid', 'distinct'],
            'target_order_id' => ['required', 'uuid'],
        ]);
        if ($data['target_order_id'] === $order) {
            throw ValidationException::withMessages(['target_order_id' => 'Choose a different order.']);
        }
        $this->requireSameBranch($branch, [$data['target_order_id']], 'target_order_id');

        [$source, $target] = PosService::db()->transaction(function () use ($branch, $order, $data) {
            $locked = $this->lockAll($branch, $order, $data['version'], [$data['target_order_id']]);
            [$source, $target] = [$locked[$order], $locked[$data['target_order_id']]];
            $this->requireMergeable($source);
            $this->requireMergeable($target);

            $lines = OrderLine::query()->where('order_id', $source->id)->whereIn('id', $data['line_ids'])->lockForUpdate()->get();
            if ($lines->count() !== count($data['line_ids'])) {
                throw ValidationException::withMessages(['line_ids' => 'One or more lines are not on this order.']);
            }
            if ($lines->count() === OrderLine::query()->where('order_id', $source->id)->count()) {
                throw new RuleViolation('move_all_lines', 'To move every line, merge the orders instead.');
            }
            $this->relocate($branch, $source, $target, $lines);

            foreach ([$source, $target] as $o) {
                $o->unsetRelation('lines');
                $this->pos->refreshTotals($branch, $o);
            }
            $this->pos->saveOrder($source, 'lines_moved_out');
            $this->pos->saveOrder($target, 'lines_moved_in');
            Audit::record('order_lines_moved', $source, null, ['line_ids' => $lines->pluck('id')->all(), 'target_order_id' => $target->id], $branch->id);

            return [$source, $target];
        });

        return ApiResponse::ok(['source' => $this->present->order($source->refresh()), 'target' => $this->present->order($target->refresh())], 'Lines moved');
    }

    // ---- helpers ----

    /** Ids from another branch (or unknown) are a validation error (§2 acceptance: cross-branch 422). */
    private function requireSameBranch(Branch $branch, array $ids, string $field): void
    {
        $found = Order::query()->where('branch_id', $branch->id)->whereIn('id', $ids)->count();
        if ($found !== count($ids)) {
            throw ValidationException::withMessages([$field => 'Choose orders from this branch.']);
        }
    }

    /** Lock every order in id order (no deadlock between two merges); only the main order's version is checked. */
    private function lockAll(Branch $branch, string $main, int $version, array $others): Collection
    {
        $ids = collect([$main, ...$others])->sort()->values();

        return $ids->mapWithKeys(fn ($id) => [$id => $this->pos->lockOrder($branch, $id, $id === $main ? $version : null)]);
    }

    /** §2: open, not held, no payments, no applied bill. */
    private function requireMergeable(Order $order): void
    {
        if ($order->status !== 'open' || $order->liveBill() !== null) {
            throw new RuleViolation('order_not_mergeable', "Order {$order->order_number} is billed or closed and cannot be merged or moved.");
        }
        if ($order->payments()->where('status', 'completed')->exists()) {
            throw new RuleViolation('order_not_mergeable', "Order {$order->order_number} has payments and cannot be merged or moved.");
        }
        if ($order->held_at !== null) {
            throw new RuleViolation('order_held', "Order {$order->order_number} is on hold. Resume it first.");
        }
    }

    /** Re-point lines (and the kitchen tickets they were sent on) to $to. KDS status is kept; nothing is re-sent. */
    private function relocate(Branch $branch, Order $from, Order $to, Collection $lines): void
    {
        if ($lines->isEmpty()) {
            return;
        }
        $lineIds = $lines->pluck('id');
        $ticketIds = KitchenTicketItem::query()->whereIn('order_line_id', $lineIds)->distinct()->pluck('ticket_id');
        $split = KitchenTicketItem::query()->whereIn('ticket_id', $ticketIds)->whereNotIn('order_line_id', $lineIds)->exists();
        if ($split) {
            throw new RuleViolation('ticket_split', 'Some of these items were sent to the kitchen together with other items. Move them together.');
        }

        PosService::db()->statement('SET CONSTRAINTS ALL DEFERRED');
        OrderLine::query()->whereIn('id', $lineIds)->update(['order_id' => $to->id]);
        KitchenTicketItem::query()->whereIn('ticket_id', $ticketIds)->update(['order_id' => $to->id]);
        $to->loadMissing('table');
        $this->retagTickets($branch, $ticketIds, $to, $to->table?->code, true);
        PosService::db()->statement('SET CONSTRAINTS ALL IMMEDIATE');
    }

    /** Point tickets at the order (number, table) and hint the KDS stations. */
    private function retagTickets(Branch $branch, Collection $ticketIds, Order $order, ?string $tableCode, bool $reassign = false): void
    {
        foreach (KitchenTicket::query()->whereIn('id', $ticketIds)->lockForUpdate()->get() as $ticket) {
            $ticket->fill(['table_code' => $tableCode] + ($reassign ? ['order_id' => $order->id, 'order_number' => $order->order_number, 'order_type' => $order->order_type] : []));
            $ticket->updated_at = now(); // D12: polling clients pick it up
            $ticket->save();
            $payload = ['id' => $ticket->id, 'station_id' => $ticket->station_id, 'status' => $ticket->status, 'priority' => $ticket->priority,
                'order_id' => $ticket->order_id, 'order_number' => $ticket->order_number, 'table_code' => $ticket->table_code,
                'completed_at' => $ticket->completed_at?->toIso8601String(), 'updated_at' => $ticket->updated_at->toIso8601String()];
            $this->kitchen->broadcast($branch, 'kitchen.ticket.updated', fn () => $payload);
        }
    }

    /** The old table goes back to available only if no other open or billed order sits on it. */
    private function releaseIfFree(?string $tableId, string $exceptOrderId): void
    {
        if ($tableId === null || ! DiningTable::query()->whereKey($tableId)->exists()) {
            return;
        }
        $busy = Order::query()->where('table_id', $tableId)->whereIn('status', ['open', 'billed'])->whereKeyNot($exceptOrderId)->exists();
        if (! $busy) {
            $this->pos->releaseTable($tableId);
        }
    }
}
