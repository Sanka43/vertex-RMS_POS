<?php

namespace App\Modules\Kitchen;

use App\Core\Audit\Audit;
use App\Core\Http\RuleViolation;
use App\Core\Tenant\TenantManager;
use App\Modules\Business\Branch;
use App\Modules\Pos\Order;
use App\Modules\Pos\OrderLine;
use App\Modules\Pos\PosService;
use App\Modules\Users\User;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/** Send to kitchen, bump/recall, cancel, and the realtime hints (docs/m5-spec.md). Call inside a tenant transaction. */
class KitchenService
{
    public function __construct(private PosService $pos, private TenantManager $tenants, private KitchenPresenter $present) {}

    /** D1/D18: the DB trigger creates it; this is the safety net. */
    public function defaultStation(Branch $branch): KitchenStation
    {
        return KitchenStation::query()->where('branch_id', $branch->id)->where('is_default', true)->first()
            ?? KitchenStation::create(['business_id' => $branch->business_id, 'branch_id' => $branch->id, 'name' => 'Kitchen',
                'station_code' => 'MAIN', 'is_default' => true, 'sort_order' => 0]);
    }

    /**
     * D3: send every pending, non-voided line. One ticket per station, one shared ticket number per batch.
     * Non-kitchen items go straight to `served` (D2). Returns null when nothing was pending.
     *
     * @return array{send_batch_id:?string, ticket_number:?int, tickets:Collection, lines:Collection}|null
     */
    public function send(Branch $branch, Order $order, ?User $user, string $priority = 'normal', bool $hold = false): ?array
    {
        $lines = OrderLine::query()->where('order_id', $order->id)->whereNull('voided_at')->whereNotNull('approved_at')->where('kitchen_status', 'pending')
            ->with('modifiers', 'components')->orderBy('created_at')->orderBy('id')->lockForUpdate()->get();
        if ($lines->isEmpty()) {
            return null;
        }

        // M10d d4.5: a combo line goes out as its components, each routed by its own item; a plain line is one unit.
        $units = $lines->mapWithKeys(fn (OrderLine $l) => [$l->id => $l->components->isEmpty()
            ? collect([['line' => $l, 'menu_item_id' => $l->menu_item_id, 'name' => $l->item_name, 'variant' => $l->variant_name, 'component_id' => null, 'combo' => null]])
            : $l->components->map(fn ($c) => ['line' => $l, 'menu_item_id' => $c->menu_item_id, 'name' => $c->name, 'variant' => $c->variant_name,
                'component_id' => $c->id, 'combo' => $l->item_name, 'quantity' => $c->quantity])]);

        $kitchen = DB::connection('tenant')->table('menu_items')->whereIn('id', $units->flatten(1)->pluck('menu_item_id')->unique())
            ->get(['id', 'is_kitchen_item', 'prep_minutes'])->keyBy('id');
        $prep = $kitchen->map(fn ($m) => $m->prep_minutes);
        $kitchen = $kitchen->map(fn ($m) => $m->is_kitchen_item);
        $routes = DB::connection('tenant')->table('kitchen_station_menu_items as r')
            ->join('kitchen_stations as s', 's.id', '=', 'r.station_id')
            ->where('r.branch_id', $branch->id)->whereNull('s.archived_at')->pluck('r.station_id', 'r.menu_item_id');
        $default = $this->defaultStation($branch);
        $now = now();

        $isKitchen = fn (array $u) => (bool) ($kitchen[$u['menu_item_id']] ?? true);
        [$toKitchen, $notKitchen] = $lines->partition(fn (OrderLine $l) => $units[$l->id]->contains($isKitchen));
        $kitchenUnits = $toKitchen->flatMap(fn (OrderLine $l) => $units[$l->id]->filter($isKitchen)->values());
        foreach ($notKitchen as $line) {
            $line->forceFill(['kitchen_status' => 'served', 'kitchen_updated_at' => $now])->save();
        }

        $batch = (string) Str::uuid7();
        $tickets = collect();
        $number = null;
        if ($toKitchen->isNotEmpty()) {
            $date = $this->pos->businessDate($branch); // D4: the day it reaches the kitchen, branch timezone
            $number = $this->pos->nextNumber($branch, $date, 'last_ticket_number');
            $stations = KitchenStation::query()->whereIn('id', $kitchenUnits->map(fn ($u) => $routes[$u['menu_item_id']] ?? $default->id)->unique())->get()->keyBy('id');
            $order->loadMissing('table');

            foreach ($kitchenUnits->groupBy(fn ($u) => $routes[$u['menu_item_id']] ?? $default->id) as $stationId => $group) {
                $ticket = KitchenTicket::create([
                    'business_id' => $order->business_id, 'branch_id' => $branch->id, 'order_id' => $order->id, 'station_id' => $stationId,
                    'send_batch_id' => $batch, 'ticket_number' => $number, 'business_date' => $date,
                    'status' => $hold ? 'held' : 'new', 'held_at' => $hold ? $now : null, 'priority' => $priority, 'order_number' => $order->order_number, 'order_type' => $order->order_type,
                    'table_code' => $order->table?->code, 'note' => $order->note, 'sent_by' => $user?->id, 'received_at' => $now,
                ]);
                foreach ($group as $u) {
                    $line = $u['line'];
                    KitchenTicketItem::create([
                        'ticket_id' => $ticket->id, 'order_id' => $order->id, 'order_line_id' => $line->id, 'order_line_component_id' => $u['component_id'],
                        'combo_name' => $u['combo'] ? mb_substr($u['combo'], 0, 120) : null,
                        'item_name' => mb_substr($u['name'], 0, 120), 'variant_name' => $u['variant'] ? mb_substr($u['variant'], 0, 60) : null,
                        'quantity' => $u['component_id'] ? (string) BigDecimal::of($line->quantity)->multipliedBy(BigDecimal::of($u['quantity'])) : $line->quantity,
                        'line_note' => $line->note, 'status' => 'pending', 'prep_minutes' => $prep[$u['menu_item_id']] ?? null,
                        'modifiers' => $line->modifiers->map(fn ($m) => ['group_name' => $m->group_name, 'option_name' => $m->option_name])->values()->all(),
                    ]);
                    $line->forceFill(['kitchen_status' => 'sent', 'kitchen_updated_at' => $now])->save();
                }
                $this->event($ticket, null, 'sent', null, $ticket->status, $user);
                $ticket->setRelation('station', $stations[$stationId]);
                $tickets->push($ticket);
            }
            foreach ($tickets as $ticket) {
                // c4: a held ticket is announced as `held` (POS sees it; the active board ignores it until `fired`).
                $this->broadcast($branch, $hold ? 'kitchen.ticket.held' : 'kitchen.ticket.created', fn () => $this->present->ticket($ticket->refresh()->load('items', 'station')));
            }
        }

        Audit::record('sent_to_kitchen', $order, null, ['send_batch_id' => $batch, 'ticket_number' => $number,
            'ticket_ids' => $tickets->pluck('id')->all(), 'served_line_ids' => $notKitchen->pluck('id')->values()->all(), 'held' => $hold], $branch->id);

        return ['send_batch_id' => $tickets->isEmpty() ? null : $batch, 'ticket_number' => $number, 'tickets' => $tickets, 'lines' => $lines];
    }

    /** D8: cancel the kitchen items of these order lines, except those already served. */
    public function cancelLines(Branch $branch, Collection $lineIds, User $user): void
    {
        $items = KitchenTicketItem::query()->whereIn('order_line_id', $lineIds)->whereNotIn('status', ['served', 'cancelled'])->get();
        foreach ($items->groupBy('ticket_id') as $ticketId => $group) {
            $ticket = KitchenTicket::query()->lockForUpdate()->findOrFail($ticketId);
            foreach ($group as $item) {
                $this->move($branch, $ticket, $item->refresh(), 'cancelled', 'cancelled', $user);
            }
            $this->sync($branch, $ticket);
        }
    }

    /** Move one item to $to: item, order line, event, broadcast. The caller locks the ticket and calls sync(). */
    public function move(Branch $branch, KitchenTicket $ticket, KitchenTicketItem $item, string $to, string $eventType, User $user): void
    {
        $from = $item->status;
        $now = now();
        $item->status = $to;
        if (isset(KitchenTicketItem::STAMP[$to])) {
            $item->{KitchenTicketItem::STAMP[$to]} = $now;
        }
        if ($eventType === 'recalled' && isset(KitchenTicketItem::STAMP[$from])) {
            $item->{KitchenTicketItem::STAMP[$from]} = null;
        }
        $item->save();

        $lineStatus = KitchenTicketItem::LINE_STATUS[$to];
        if ($item->order_line_component_id !== null) {
            // M10d d4.5: a combo line is only as far along as its slowest live component.
            $live = KitchenTicketItem::query()->where('order_line_id', $item->order_line_id)->pluck('status')->reject(fn ($s) => $s === 'cancelled');
            $lineStatus = $live->isEmpty() ? 'cancelled'
                : KitchenTicketItem::LINE_STATUS[collect(KitchenTicketItem::FLOW)->first(fn ($s) => $live->contains($s))];
        }
        OrderLine::query()->whereKey($item->order_line_id)->update(['kitchen_status' => $lineStatus, 'kitchen_updated_at' => $now]);
        $this->event($ticket, $item, $eventType, $from, $to, $user);

        $payload = ['id' => $item->id, 'ticket_id' => $ticket->id, 'station_id' => $ticket->station_id, 'order_id' => $item->order_id,
            'order_line_id' => $item->order_line_id, 'status' => $to, 'line_kitchen_status' => $lineStatus,
            'updated_at' => $item->updated_at->toIso8601String()];
        $this->broadcast($branch, 'kitchen.item.updated', fn () => $payload);
    }

    /** D6: store the derived ticket status, always touch updated_at (polling, D12), hint if status changed. */
    public function sync(Branch $branch, KitchenTicket $ticket, bool $priorityChanged = false): void
    {
        $statuses = $ticket->items()->pluck('status')->reject(fn ($s) => $s === 'cancelled');
        $status = match (true) {
            $statuses->isEmpty() => 'cancelled',
            // c4: a held ticket stays held until fired (only pending items can be on it).
            $statuses->every(fn ($s) => $s === 'pending') => $ticket->status === 'held' ? 'held' : 'new',
            $statuses->every(fn ($s) => $s === 'served') => 'completed',
            $statuses->every(fn ($s) => in_array($s, ['ready', 'served'], true)) => 'ready',
            default => 'in_progress',
        };
        $changed = $status !== $ticket->status;
        $ticket->status = $status;
        $ticket->completed_at = $status === 'completed' ? ($ticket->completed_at ?? now()) : null;
        $ticket->updated_at = now();
        $ticket->save();

        if ($changed || $priorityChanged) {
            $payload = ['id' => $ticket->id, 'station_id' => $ticket->station_id, 'status' => $ticket->status, 'priority' => $ticket->priority,
                'completed_at' => $ticket->completed_at?->toIso8601String(), 'updated_at' => $ticket->updated_at->toIso8601String()];
            $this->broadcast($branch, 'kitchen.ticket.updated', fn () => $payload);
        }
        if ($changed && $status === 'ready') {
            $this->broadcastReady($branch, $ticket);
        }
    }

    /** M10d d2.3: ids, labels and time only; no prices or customer details. */
    private function broadcastReady(Branch $branch, KitchenTicket $ticket): void
    {
        $order = Order::query()->with('table:id,code')->find($ticket->order_id);
        if ($order === null) {
            return;
        }
        $payload = ['order_id' => $order->id, 'order_number' => $order->order_number, 'ticket_id' => $ticket->id,
            'station_name' => $ticket->station()->value('name'), 'order_type' => $order->order_type,
            'table_label' => $order->table?->code, 'assigned_user_id' => $order->assigned_user_id,
            'ready_at' => $ticket->updated_at->toIso8601String()];
        $this->broadcast($branch, 'order.ready', fn () => $payload, 'foh');
    }

    /** c4: held -> new. Timers count from fire, so received_at moves to now. Broadcast as a new ticket. */
    public function fire(Branch $branch, KitchenTicket $ticket, User $user): void
    {
        if ($ticket->status !== 'held') {
            throw new RuleViolation('ticket_not_held', 'This ticket is not held.', 409);
        }
        $now = now();
        $ticket->forceFill(['status' => 'new', 'fired_at' => $now, 'received_at' => $now, 'updated_at' => $now])->save();
        $this->event($ticket, null, 'fired', 'held', 'new', $user);
        Audit::record('kitchen_ticket.fired', $ticket, null, ['ticket_number' => $ticket->ticket_number], $branch->id);
        $this->broadcast($branch, 'kitchen.ticket.created', fn () => $this->present->ticket($ticket->refresh()->load('items', 'station')));
    }

    /** c4: new -> held, only while nothing on it has started. */
    public function hold(Branch $branch, KitchenTicket $ticket, User $user): void
    {
        if ($ticket->status !== 'new') {
            throw new RuleViolation('ticket_not_holdable', 'Only a ticket that has not been started can be held.', 409);
        }
        $now = now();
        $ticket->forceFill(['status' => 'held', 'held_at' => $now, 'updated_at' => $now])->save();
        $this->event($ticket, null, 'held', 'new', 'held', $user);
        Audit::record('kitchen_ticket.held', $ticket, null, ['ticket_number' => $ticket->ticket_number], $branch->id);
        $payload = ['id' => $ticket->id, 'station_id' => $ticket->station_id, 'status' => 'held', 'priority' => $ticket->priority,
            'completed_at' => null, 'updated_at' => $now->toIso8601String()];
        $this->broadcast($branch, 'kitchen.ticket.updated', fn () => $payload);
    }

    /** D5: one step forward or back, with the D15 from_status check and the recall window. */
    public function step(Branch $branch, KitchenTicket $ticket, KitchenTicketItem $item, int $dir, User $user): void
    {
        if ($ticket->status === 'held') {
            throw new RuleViolation('ticket_held', 'This ticket is held. Fire it first.', 409);
        }
        $at = array_search($item->status, KitchenTicketItem::FLOW, true);
        $to = $at === false ? null : (KitchenTicketItem::FLOW[$at + $dir] ?? null);
        if ($to === null) {
            throw new RuleViolation('invalid_kitchen_transition', $item->status === 'cancelled'
                ? 'This item was cancelled.' : ($dir > 0 ? 'This item is already served.' : 'This item has not been started.'));
        }
        if ($dir < 0 && $item->updated_at->lt(now()->subMinutes((int) config('rms.kds.recall_minutes', 30)))) {
            throw new RuleViolation('recall_window_expired', 'This item can no longer be recalled.');
        }
        $this->move($branch, $ticket, $item, $to, $dir > 0 ? 'bumped' : 'recalled', $user);
    }

    public function event(KitchenTicket $ticket, ?KitchenTicketItem $item, string $type, ?string $from, ?string $to, ?User $user): void
    {
        DB::connection('tenant')->table('kitchen_ticket_events')->insert([
            'id' => (string) Str::uuid7(), 'ticket_id' => $ticket->id, 'ticket_item_id' => $item?->id, 'event_type' => $type,
            'from_status' => $from, 'to_status' => $to, 'user_id' => $user?->id, 'created_at' => now(),
        ]);
    }

    /**
     * D11: hint clients only after the transaction commits (a rollback sends nothing). The payload is built
     * at commit time; a Reverb outage is logged and never fails the request that already committed.
     */
    public function broadcast(Branch $branch, string $name, \Closure $payload, string $channel = 'kitchen'): void
    {
        $tenantId = $this->tenants->current()?->id;
        if ($tenantId === null) {
            return;
        }
        DB::connection('tenant')->afterCommit(function () use ($tenantId, $branch, $name, $payload, $channel) {
            try {
                event(new KitchenEvent($name, $tenantId, $branch->id, $payload(), $channel));
            } catch (Throwable $e) {
                Log::warning('Kitchen broadcast failed', ['event' => $name, 'error' => $e->getMessage()]);
            }
        });
    }
}
