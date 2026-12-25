<?php

namespace App\Modules\Pos;

use App\Modules\Users\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** JSON shapes from docs/m4-spec.md §5. */
class Presenter
{
    /** @var array<string, array{id:string, name:string}|null> */
    private array $users = [];

    public function user(?string $id): ?array
    {
        if ($id === null) {
            return null;
        }
        if (! array_key_exists($id, $this->users)) {
            $u = User::query()->find($id, ['id', 'name']);
            $this->users[$id] = $u ? ['id' => $u->id, 'name' => $u->name] : null;
        }

        return $this->users[$id];
    }

    public function orderRow(Order $order): array
    {
        return [
            'id' => $order->id, 'branch_id' => $order->branch_id, 'order_number' => $order->order_number,
            'business_date' => $order->business_date->format('Y-m-d'), 'order_type' => $order->order_type,
            // M13c decision 5: kiosk orders show as "Awaiting payment" until paid.
            'source' => $order->kiosk_id !== null ? 'kiosk' : null, 'awaiting_payment' => $order->kiosk_id !== null && in_array($order->status, ['open', 'billed'], true),
            'table' => $order->table ? ['id' => $order->table->id, 'code' => $order->table->code] : null,
            'guest_count' => $order->guest_count, 'customer_id' => $order->customer_id, 'customer_name' => $order->customer_name, 'customer_phone' => $order->customer_phone,
            'pickup_at' => $order->pickup_at?->toIso8601String(), 'delivery_address' => $order->delivery_address, 'delivery_fee' => $order->delivery_fee,
            'assigned_user' => $this->user($order->assigned_user_id),
            'note' => $order->note, 'status' => $order->status, 'version' => $order->version, 'currency_code' => $order->currency_code,
            'subtotal' => $order->subtotal, 'discount_total' => $order->discount_total, 'service_charge_total' => $order->service_charge_total,
            'tax_total' => $order->tax_total, 'grand_total' => $order->grand_total, 'paid_total' => $order->paid_total,
            'refunded_total' => $order->refunded_total, 'totals_are_estimate' => $order->status === 'open',
            'loyalty' => (int) $order->loyalty_points_redeemed === 0 ? null
                : ['points' => (int) $order->loyalty_points_redeemed, 'amount' => Money::str($order->loyalty_discount)],
            'discount' => $order->discount_type === null ? null
                : ['type' => $order->discount_type, 'value' => $order->discount_value, 'reason' => $order->discount_reason],
            'opened_by' => $this->user($order->opened_by), 'opened_at' => $order->opened_at?->toIso8601String(),
            'closed_at' => $order->closed_at?->toIso8601String(), 'cancelled_at' => $order->cancelled_at?->toIso8601String(),
            'cancel_reason' => $order->cancel_reason,
            'held_at' => $order->held_at?->toIso8601String(), 'held_by' => $this->user($order->held_by), 'hold_label' => $order->hold_label,
        ];
    }

    public function order(Order $order): array
    {
        $order->loadMissing(['table', 'lines.modifiers', 'lines.components']);
        $bill = $order->liveBill();
        // M5 D13: one query for the station of every sent line.
        $stations = DB::connection('tenant')->table('kitchen_ticket_items as i')->join('kitchen_tickets as t', 't.id', '=', 'i.ticket_id')
            ->join('kitchen_stations as s', 's.id', '=', 't.station_id')->where('i.order_id', $order->id)->pluck('s.name', 'i.order_line_id');

        return $this->orderRow($order) + [
            'lines' => $order->lines->map(fn (OrderLine $l) => $this->line($l, $stations[$l->id] ?? null))->all(),
            'bill' => $bill ? $this->bill($bill) : null,
            'payments' => $order->payments()->get()->map(fn (Payment $p) => $this->payment($p))->all(),
            'refunds' => $order->refunds()->with('lines')->get()->map(fn (Refund $r) => $this->refund($r))->all(),
        ];
    }

    public function line(OrderLine $l, ?string $stationName = null): array
    {
        return [
            'id' => $l->id, 'item_variant_id' => $l->item_variant_id, 'item_name' => $l->item_name, 'variant_name' => $l->variant_name,
            'sku' => $l->sku, 'quantity' => $l->quantity, 'unit_price' => $l->unit_price, 'modifiers_total' => $l->modifiers_total,
            'modifiers' => $l->modifiers->map(fn ($m) => ['group_name' => $m->group_name, 'option_name' => $m->option_name,
                'price_delta' => Money::str($m->price_delta), 'quantity' => (int) $m->quantity])->all(),
            // M10d d4.3: combo components (empty for plain items).
            'components' => $l->components->map(fn ($c) => ['group_name' => $c->group_name, 'menu_item_id' => $c->menu_item_id, 'item_variant_id' => $c->item_variant_id,
                'name' => $c->name, 'variant_name' => $c->variant_name, 'price_delta' => Money::str($c->price_delta), 'quantity' => Money::of($c->quantity)->strippedOfTrailingZeros()->__toString()])->values()->all(),
            'line_subtotal' => $l->line_subtotal,
            'discount' => $l->line_discount_type === null ? null
                : ['type' => $l->line_discount_type, 'value' => $l->line_discount_value, 'reason' => $l->discount_reason],
            'discount_amount' => $l->line_discount_amount,
            'promotion' => $l->promotion_id === null ? null : ['id' => $l->promotion_id, 'name' => $l->promotion_name, 'discount' => Money::str($l->promotion_discount)],
            'note' => $l->note, 'seat_no' => $l->seat_no, 'kitchen_status' => $l->kitchen_status,
            'station_name' => $stationName, 'kitchen_updated_at' => $l->kitchen_updated_at ? Carbon::parse($l->kitchen_updated_at)->toIso8601String() : null,
            'voided_at' => $l->voided_at?->toIso8601String(), 'void_reason' => $l->void_reason,
            'voided_by' => $this->user($l->voided_by), 'added_by' => $this->user($l->added_by),
        ];
    }

    public function bill(Bill $bill): array
    {
        $refunded = RefundLine::query()->where('bill_id', $bill->id)
            ->groupBy('bill_line_id')->selectRaw('bill_line_id, SUM(quantity) AS qty')
            ->pluck('qty', 'bill_line_id');

        return [
            'id' => $bill->id, 'order_id' => $bill->order_id, 'bill_number' => $bill->bill_number, 'status' => $bill->status,
            'subtotal' => $bill->subtotal, 'discount_total' => $bill->discount_total, 'service_charge_total' => $bill->service_charge_total,
            'tax_total' => $bill->tax_total, 'tax_inclusive_total' => $bill->tax_inclusive_total, 'grand_total' => $bill->grand_total,
            'paid_total' => $bill->paid_total, 'balance_due' => $bill->balance_due, 'delivery_fee' => $bill->delivery_fee,
            'promotion_total' => Money::str($bill->promotion_total ?? '0'),
            'lines' => $bill->lines()->get()->map(fn (BillLine $l) => [
                'refunded_quantity' => Money::of($refunded[$l->id] ?? '0')->toScale(3)->__toString(),
                'id' => $l->id, 'order_line_id' => $l->order_line_id, 'description' => $l->description,
                'quantity' => Money::of($l->quantity)->toScale(3)->__toString(), 'unit_price' => Money::str($l->unit_price),
                'discount_amount' => Money::str($l->discount_amount), 'net_amount' => Money::str($l->net_amount),
                'service_charge_amount' => Money::str($l->service_charge_amount), 'tax_amount' => Money::str($l->tax_amount),
                'total_amount' => Money::str($l->total_amount),
                'promotion_name' => $l->promotion_name, 'promotion_discount' => Money::str($l->promotion_discount ?? '0'),
            ])->all(),
            'taxes' => $bill->taxes()->get()->map(fn (BillTax $t) => [
                'tax_profile_id' => $t->tax_profile_id, 'tax_name' => $t->tax_name, 'tax_type' => $t->tax_type,
                'rate' => Money::of($t->rate)->toScale(4)->__toString(), 'is_inclusive' => (bool) $t->is_inclusive,
                'taxable_amount' => Money::str($t->taxable_amount), 'tax_amount' => Money::str($t->tax_amount),
            ])->all(),
            // M10c §c2: live parts of a split bill; empty when not split.
            'splits' => BillSplit::query()->where('bill_id', $bill->id)->where('status', '!=', 'void')->orderBy('part_no')->with('lines')->get()
                ->map(fn (BillSplit $s) => ['id' => $s->id, 'part_no' => $s->part_no, 'label' => $s->label, 'seat_no' => $s->seat_no, 'status' => $s->status]
                    + array_combine(BillSplit::MONEY, array_map(fn ($c) => Money::str($s->{$c}), BillSplit::MONEY))
                    + ['lines' => $s->lines->map(fn (BillSplitLine $l) => ['bill_line_id' => $l->bill_line_id,
                        'quantity' => Money::of($l->quantity)->toScale(3)->__toString(), 'total_amount' => Money::str($l->total_amount)])->all()])->all(),
            'issued_by' => $this->user($bill->issued_by), 'issued_at' => $bill->issued_at?->toIso8601String(),
            'print_count' => $bill->print_count,
            'voided_at' => $bill->voided_at?->toIso8601String(), 'void_reason' => $bill->void_reason,
        ];
    }

    public function payment(Payment $p): array
    {
        return [
            'id' => $p->id, 'bill_id' => $p->bill_id, 'bill_split_id' => $p->bill_split_id, 'method' => $p->method, 'amount' => $p->amount, 'tendered' => $p->tendered,
            'change_due' => $p->change_due, 'reference' => $p->reference, 'status' => $p->status,
            'received_by' => $this->user($p->received_by), 'received_at' => $p->received_at?->toIso8601String(),
            'voided_at' => $p->voided_at?->toIso8601String(), 'void_reason' => $p->void_reason,
        ];
    }

    public function refund(Refund $r): array
    {
        return [
            'id' => $r->id, 'amount' => $r->amount, 'method' => $r->method, 'reference' => $r->reference, 'reason' => $r->reason,
            'lines' => $r->lines->map(fn (RefundLine $l) => ['bill_line_id' => $l->bill_line_id,
                'quantity' => Money::of($l->quantity)->toScale(3)->__toString(), 'amount' => Money::str($l->amount)])->all(),
            'refunded_by' => $this->user($r->refunded_by), 'refunded_at' => $r->refunded_at?->toIso8601String(),
        ];
    }
}
