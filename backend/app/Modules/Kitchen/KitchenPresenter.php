<?php

namespace App\Modules\Kitchen;

use App\Modules\Pos\Presenter;

/** JSON shapes of docs/m5-spec.md §5.1 and §5.3. No prices. */
class KitchenPresenter
{
    public function __construct(private Presenter $pos) {}

    public static function settings(): array
    {
        return ['warn_minutes' => (int) config('rms.kds.warn_minutes'), 'late_minutes' => (int) config('rms.kds.late_minutes'),
            'recall_minutes' => (int) config('rms.kds.recall_minutes')];
    }

    public function station(KitchenStation $s): array
    {
        return [
            'id' => $s->id, 'branch_id' => $s->branch_id, 'name' => $s->name, 'station_code' => $s->station_code,
            'is_default' => $s->is_default, 'sort_order' => $s->sort_order,
            'item_count' => (int) ($s->item_count ?? 0), 'active_ticket_count' => (int) ($s->active_ticket_count ?? 0),
            'archived_at' => $s->archived_at?->toIso8601String(), 'settings' => self::settings(),
            'created_at' => $s->created_at?->toIso8601String(), 'updated_at' => $s->updated_at?->toIso8601String(),
        ];
    }

    /** Expects `items` and `station` loaded. */
    public function ticket(KitchenTicket $t): array
    {
        return [
            'id' => $t->id, 'branch_id' => $t->branch_id, 'station_id' => $t->station_id, 'station_name' => $t->station?->name,
            'ticket_number' => $t->ticket_number, 'send_batch_id' => $t->send_batch_id, 'order_id' => $t->order_id,
            'order_number' => $t->order_number, 'order_type' => $t->order_type, 'table_code' => $t->table_code, 'note' => $t->note,
            'status' => $t->status, 'priority' => $t->priority,
            'received_at' => $t->received_at?->toIso8601String(), 'completed_at' => $t->completed_at?->toIso8601String(),
            'sent_by' => $this->pos->user($t->sent_by),
            'items' => $t->items->map(fn (KitchenTicketItem $i) => [
                'id' => $i->id, 'order_line_id' => $i->order_line_id, 'item_name' => $i->item_name, 'variant_name' => $i->variant_name,
                'quantity' => $i->quantity, 'modifiers' => $i->modifiers ?? [], 'line_note' => $i->line_note, 'status' => $i->status,
                'started_at' => $i->started_at?->toIso8601String(), 'ready_at' => $i->ready_at?->toIso8601String(),
                'served_at' => $i->served_at?->toIso8601String(), 'cancelled_at' => $i->cancelled_at?->toIso8601String(),
            ])->values()->all(),
            'updated_at' => $t->updated_at?->toIso8601String(),
        ];
    }
}
