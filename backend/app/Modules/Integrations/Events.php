<?php

namespace App\Modules\Integrations;

/**
 * M14b event catalogue (docs/m14-spec.md "b. Decisions" 2–3). Notification events go to staff; webhook events go to tenant endpoints.
 * `permission` picks who is notified: users holding it for the event's branch (tenant-wide events: Owners).
 */
final class Events
{
    /** event => [label, permission that receives it] */
    public const NOTIFICATIONS = [
        'low_stock' => ['Low stock', 'inventory.view'],
        'order_failed' => ['Order failed to sync', 'sync.conflicts.manage'],
        'shift_variance' => ['Shift closed with cash variance', 'pos.shift.approve'],
        'reservation_confirmed' => ['Reservation confirmed', 'reservations.view'],
        'online_order_status' => ['Online order status changed', 'online.orders'],
        'integration_failure' => ['Integration failing', 'integrations.view'],
    ];

    public const WEBHOOKS = ['order.paid', 'online_order.status_changed', 'reservation.confirmed', 'stock.low', 'shift.closed', 'ping'];

    /** Notification event => webhook event (same moment, tenant-facing name). */
    public const WEBHOOK_OF = [
        'low_stock' => 'stock.low', 'reservation_confirmed' => 'reservation.confirmed',
        'online_order_status' => 'online_order.status_changed',
    ];
}
