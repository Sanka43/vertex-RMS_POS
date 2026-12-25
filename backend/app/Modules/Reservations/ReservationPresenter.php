<?php

namespace App\Modules\Reservations;

use App\Modules\Tables\DiningTable;

/** JSON shapes for reservations and waitlist entries (docs/m13-spec.md §a API). */
class ReservationPresenter
{
    public static function reservation(Reservation $r, ?DiningTable $table = null, array $extra = []): array
    {
        $end = $r->starts_at->copy()->addMinutes($r->duration_minutes);

        return [
            'id' => $r->id, 'branch_id' => $r->branch_id, 'customer_id' => $r->customer_id,
            'guest_name' => $r->guest_name, 'guest_phone' => $r->guest_phone, 'party_size' => $r->party_size,
            'starts_at' => $r->starts_at->toIso8601String(), 'ends_at' => $end->toIso8601String(), 'duration_minutes' => $r->duration_minutes,
            'special_requests' => $r->special_requests, 'status' => $r->status, 'source' => $r->source, 'cancel_reason' => $r->cancel_reason,
            'table_id' => $r->table_id, 'table_code' => $table?->code, 'order_id' => $r->order_id,
            'seated_at' => $r->seated_at?->toIso8601String(), 'created_at' => $r->created_at?->toIso8601String(),
        ] + $extra;
    }

    public static function entry(WaitlistEntry $e, ?int $position = null, ?int $estimate = null, ?DiningTable $table = null): array
    {
        return [
            'id' => $e->id, 'branch_id' => $e->branch_id, 'guest_name' => $e->guest_name, 'guest_phone' => $e->guest_phone,
            'party_size' => $e->party_size, 'quoted_wait_minutes' => $e->quoted_wait_minutes, 'status' => $e->status,
            'position' => $position, 'estimated_wait_minutes' => $estimate,
            'table_id' => $e->table_id, 'table_code' => $table?->code,
            'notified_at' => $e->notified_at?->toIso8601String(), 'seated_at' => $e->seated_at?->toIso8601String(),
            'left_at' => $e->left_at?->toIso8601String(), 'created_at' => $e->created_at?->toIso8601String(),
        ];
    }
}
