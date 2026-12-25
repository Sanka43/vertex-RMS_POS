<?php

namespace App\Modules\Online;

use App\Modules\Business\Branch;
use App\Modules\Pos\Money;
use App\Modules\Pos\Order;
use App\Modules\Pos\OrderLine;
use App\Modules\Qr\QrPresenter;

/** JSON for online ordering (docs/m13-spec.md §b API). Public shapes carry no PII beyond the first name (decision 3). */
class OnlinePresenter
{
    public function __construct(private QrPresenter $qr) {}

    public function settings(Branch $branch, ?OnlineSettings $s): array
    {
        return [
            'branch_id' => $branch->id, 'configured' => $s !== null, 'public_slug' => $s?->public_slug,
            'enabled' => $s?->enabled ?? false, 'accepting_orders' => $s?->accepting_orders ?? true,
            'pickup_enabled' => $s?->pickup_enabled ?? true, 'delivery_enabled' => $s?->delivery_enabled ?? false,
            'minimum_order' => Money::str($s?->minimum_order ?? '0'), 'pickup_prep_minutes' => $s?->pickup_prep_minutes ?? 20,
            'delivery_minutes' => $s?->delivery_minutes ?? 45, 'open' => $s !== null && OnlineService::isOpen($branch, $s),
            'updated_at' => $s?->updated_at?->toIso8601String(),
        ];
    }

    public function zone(DeliveryZone $z, bool $public = false): array
    {
        $out = ['id' => $z->id, 'name' => $z->name, 'delivery_fee' => Money::str($z->delivery_fee),
            'minimum_order' => $z->minimum_order === null ? null : Money::str($z->minimum_order), 'boundary_description' => $z->boundary_description];

        return $public ? $out : $out + ['status' => $z->status, 'sort_order' => $z->sort_order, 'updated_at' => $z->updated_at?->toIso8601String()];
    }

    /** GET public store. */
    public function store(Branch $branch, OnlineSettings $s, $zones): array
    {
        return [
            'branch' => ['name' => $branch->name, 'currency' => $branch->currency ?: config('rms.default_currency')],
            'open' => OnlineService::isOpen($branch, $s),
            'pickup_enabled' => $s->pickup_enabled, 'delivery_enabled' => $s->delivery_enabled,
            'minimum_order' => Money::str($s->minimum_order), 'pickup_prep_minutes' => $s->pickup_prep_minutes, 'delivery_minutes' => $s->delivery_minutes,
            'zones' => $s->delivery_enabled ? $zones->map(fn ($z) => $this->zone($z, true))->values()->all() : [],
            'categories' => $this->qr->categories($branch, 'online'),
        ];
    }

    /** @param  list<OrderLine>  $lines */
    public function quote(Order $order, array $lines): array
    {
        return [
            'lines' => array_map(fn (OrderLine $l) => $this->line($l), $lines),
            'totals' => $this->totals($order),
        ];
    }

    public function placed(OnlineOrder $o): array
    {
        $order = $o->order;

        return [
            'order_number' => $order->order_number, 'tracking_token' => $o->tracking_token_encrypted,
            'status' => $o->online_status, 'fulfilment' => $o->fulfilment, 'totals' => $this->totals($order),
            'placed_at' => $o->created_at->toIso8601String(),
        ];
    }

    /** GET tracking: status and ETA only. */
    public function tracking(OnlineOrder $o, Branch $branch): array
    {
        return [
            'order_number' => $o->order->order_number, 'status' => $o->online_status, 'fulfilment' => $o->fulfilment,
            'first_name' => $o->customer_first_name, 'eta_at' => $o->eta_at?->toIso8601String(), 'branch_name' => $branch->name,
            'placed_at' => $o->created_at->toIso8601String(), 'updated_at' => $o->updated_at->toIso8601String(),
        ];
    }

    /** Staff queue card / detail. */
    public function order(OnlineOrder $o, bool $detail = false): array
    {
        $order = $o->order;
        $out = [
            'id' => $o->id, 'order_id' => $o->order_id, 'order_number' => $order->order_number, 'order_status' => $order->status,
            'online_status' => $o->online_status, 'next' => $o->next(), 'fulfilment' => $o->fulfilment,
            'customer_name' => $order->customer_name, 'customer_phone' => $o->customer_phone,
            'delivery_address' => $order->delivery_address, 'zone' => $o->zone ? ['id' => $o->zone->id, 'name' => $o->zone->name] : null,
            'note' => $order->note, 'eta_at' => $o->eta_at?->toIso8601String(), 'reason' => $o->reason,
            'rider' => $o->rider ? ['employee_id' => $o->rider->id, 'name' => trim($o->rider->first_name.' '.$o->rider->last_name)] : null,
            'rider_assigned_at' => $o->rider_assigned_at?->toIso8601String(),
            'grand_total' => Money::str($order->grand_total), 'line_count' => $order->lines()->whereNull('voided_at')->count(),
            'placed_at' => $o->created_at->toIso8601String(), 'updated_at' => $o->updated_at->toIso8601String(),
        ];
        if ($detail) {
            $out['lines'] = $order->lines()->whereNull('voided_at')->with('modifiers', 'components')->orderBy('created_at')->get()
                ->map(fn (OrderLine $l) => $this->line($l))->all();
            $out['totals'] = $this->totals($order);
            $out['events'] = $o->events->map(fn (OnlineOrderEvent $e) => ['type' => $e->type, 'from' => $e->from_status, 'to' => $e->to_status,
                'reason' => $e->reason, 'rider_employee_id' => $e->rider_employee_id, 'user_id' => $e->user_id, 'at' => $e->created_at->toIso8601String()])->all();
        }

        return $out;
    }

    private function line(OrderLine $l): array
    {
        return [
            'name' => $l->item_name, 'variant' => $l->variant_name, 'qty' => (int) $l->quantity,
            'modifiers' => $l->modifiers->pluck('option_name')->values()->all(), 'components' => $l->components->pluck('name')->values()->all(),
            'note' => $l->note, 'price' => Money::str($l->line_subtotal),
            'promotion' => $l->promotion_id === null ? null : ['name' => $l->promotion_name, 'discount' => Money::str($l->promotion_discount)],
        ];
    }

    private function totals(Order $order): array
    {
        return [
            'subtotal' => Money::str($order->subtotal), 'discount_total' => Money::str($order->discount_total),
            'service_charge_total' => Money::str($order->service_charge_total), 'tax_total' => Money::str($order->tax_total),
            'delivery_fee' => Money::str($order->delivery_fee), 'grand_total' => Money::str($order->grand_total),
        ];
    }
}
