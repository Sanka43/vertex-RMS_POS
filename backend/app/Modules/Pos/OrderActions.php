<?php

namespace App\Modules\Pos;

use App\Core\Audit\Audit;
use App\Core\Authorization\Access;
use App\Core\Http\RuleViolation;
use App\Modules\Business\Branch;
use App\Modules\Customers\LoyaltyService;
use App\Modules\Integrations\Webhooks;
use App\Modules\Inventory\InventoryService;
use App\Modules\Kiosk\KioskService;
use App\Modules\Kitchen\KitchenService;
use App\Modules\Users\User;
use Brick\Math\BigDecimal;
use Illuminate\Validation\ValidationException;

/**
 * Order writes shared by the online controllers (m4-spec §5) and offline sync (m6-spec), so both apply the same rules.
 * Call inside a tenant transaction; callers lock the order first (PosService::lockOrder).
 */
class OrderActions
{
    public function __construct(private PosService $pos, private KitchenService $kitchen, private InventoryService $inventory, private ShiftService $shifts, private Access $access, private LoyaltyService $loyalty) {}

    /** Open a new order (m4-spec §5.1). $data: order_type, table_id?, guest_count?, note?, customer_name?, customer_phone?, client_order_id? */
    public function open(Branch $branch, array $data): Order
    {
        $date = $this->pos->businessDate($branch);
        // M13c decision 3: a kiosk eat-in order is dine_in without a table.
        $table = $data['order_type'] === 'dine_in' && empty($data['kiosk_id']) ? $this->pos->claimTable($branch, $data['table_id']) : null;
        // M10c §c1.4-5: the table's waiter, else the opener when they can take orders here.
        $opener = auth()->user();
        $assigned = $table?->assigned_user_id
            ?? ($opener instanceof User && $this->access->allows($opener, 'orders.manage', $branch->business_id, $branch->id) ? $opener->id : null);
        $delivery = $data['order_type'] === 'delivery';

        $order = Order::create([
            'business_id' => $branch->business_id, 'branch_id' => $branch->id,
            'order_number' => PosService::formatNumber($date, $this->pos->nextNumber($branch, $date, 'last_order_number')),
            'business_date' => $date, 'order_type' => $data['order_type'], 'table_id' => $table?->id,
            'guest_count' => $data['guest_count'] ?? null, 'note' => $data['note'] ?? null,
            'customer_name' => $data['customer_name'] ?? null, 'customer_phone' => $data['customer_phone'] ?? null,
            'client_order_id' => $data['client_order_id'] ?? null,
            'pickup_at' => $data['order_type'] === 'pickup' ? ($data['pickup_at'] ?? null) : null,
            'delivery_address' => $delivery ? ($data['delivery_address'] ?? null) : null,
            'delivery_fee' => $delivery ? (string) Money::round(Money::of($data['delivery_fee'] ?? '0')) : '0.00',
            'assigned_user_id' => $assigned, 'kiosk_id' => $data['kiosk_id'] ?? null,
            'status' => 'open', 'currency_code' => $branch->currency ?: config('rms.default_currency'),
            'version' => 1, 'opened_by' => auth()->id(), 'opened_at' => now(),
        ]);
        $this->pos->history($order, null, 'open');
        Audit::created($order, $branch->id);

        return $order;
    }

    /**
     * M10c §c1.4: an assignee must be an active user who can take orders in this branch.
     * Anything else is a 422 on $field (never reveals whether the user exists elsewhere).
     */
    public function assignee(Branch $branch, string $userId, string $field = 'assigned_user_id'): User
    {
        $user = User::query()->whereKey($userId)->where('status', 'active')->first();
        if (! $user || ! $this->access->allows($user, 'orders.manage', $branch->business_id, $branch->id)) {
            throw ValidationException::withMessages([$field => 'Choose an active staff member of this branch.']);
        }

        return $user;
    }

    /** Set or clear the waiter of an order (M10c §c1.4). Saves the order and audits the change. */
    public function assign(Branch $branch, Order $order, ?string $userId): void
    {
        $this->pos->requireStatus($order, ['open', 'billed'], 'order_closed', 'Only open or billed orders can be reassigned.');
        $to = $userId === null ? null : $this->assignee($branch, $userId)->id;
        if ($order->assigned_user_id === $to) {
            return;
        }
        $order->assigned_user_id = $to;
        $this->pos->saveOrder($order, 'order_assigned');
    }

    /** Void one line of an open order (m4-spec §3, M5 D8). Saves the order. */
    public function voidLine(Branch $branch, Order $order, OrderLine $line, User $user, string $reason): void
    {
        $this->pos->requireStatus($order, ['open'], 'order_not_open', 'Lines can only be voided on an open order.');
        if ($line->voided_at !== null) {
            throw new RuleViolation('line_already_voided', 'This line is already voided.');
        }
        // §3: someone else's line, older than the grace period, needs orders.cancel.
        $grace = (int) config('rms.pos.line_void_grace_minutes', 5);
        if ($line->added_by !== $user->id && $line->created_at->lt(now()->subMinutes($grace))) {
            $this->pos->authorize($user, 'orders.cancel', $branch);
        }

        $before = $this->pos->calculate($branch, $order)['totals'];
        $line->fill(['voided_at' => now(), 'voided_by' => $user->id, 'void_reason' => $reason]);
        Audit::record('line_voided', $line, null, ['void_reason' => $reason], $branch->id);
        $line->save();
        $this->kitchen->cancelLines($branch, collect([$line->id]), $user);
        $this->pos->guardOrderDiscount($user, $branch, $before, $this->pos->refreshTotals($branch, $order)['totals']);
        $this->pos->saveOrder($order);
    }

    /** Issue the bill of an open order (m4-spec §5.2). Lines still waiting for the kitchen are sent with it (M5 D3). */
    public function issueBill(Branch $branch, Order $order, User $user): Bill
    {
        $result = $this->pos->refreshTotals($branch, $order);
        if ($order->status !== 'open' || $result['models']->isEmpty()) {
            throw new RuleViolation('order_not_billable', 'Only an open order with at least one line can be billed.');
        }
        $this->pos->requireNotHeld($order);
        // M13c decision 4: a kiosk order on `on_payment` goes to the kitchen when paid, not when billed.
        if ($order->kiosk_id === null || KioskService::settings($branch)->send_to_kitchen === 'on_place') {
            $this->kitchen->send($branch, $order, $user);
        }
        $t = $result['totals'];
        $date = $this->pos->businessDate($branch);

        $bill = Bill::create([
            'business_id' => $order->business_id, 'branch_id' => $branch->id, 'order_id' => $order->id,
            'bill_number' => PosService::formatNumber($date, $this->pos->nextNumber($branch, $date, 'last_bill_number'), 'B'),
            'status' => 'issued', 'subtotal' => (string) $t['subtotal'], 'discount_total' => (string) $t['discount_total'],
            'service_charge_total' => (string) $t['service_charge_total'], 'tax_total' => (string) $t['tax_total'],
            'tax_inclusive_total' => (string) $t['tax_inclusive_total'], 'grand_total' => (string) $t['grand_total'],
            'paid_total' => '0.00', 'balance_due' => (string) $t['grand_total'], 'delivery_fee' => (string) $t['delivery_fee'], 'promotion_total' => (string) $t['promotion_total'],
            'issued_by' => $user->id, 'issued_at' => now(),
        ]);

        $result['models']->load('modifiers');
        foreach ($result['models'] as $id => $line) {
            $r = $result['lines'][$id];
            $mods = $line->modifiers->pluck('option_name')->all();
            BillLine::create([
                'bill_id' => $bill->id, 'order_line_id' => $line->id,
                'description' => mb_substr($line->item_name.($line->variant_name ? " ({$line->variant_name})" : '').($mods ? ' + '.implode(', ', $mods) : ''), 0, 255),
                'quantity' => $line->quantity, 'unit_price' => (string) Money::of($line->unit_price)->plus(Money::of($line->modifiers_total)),
                'discount_amount' => (string) Money::round($r['discount']), 'net_amount' => (string) Money::round($r['net']),
                'service_charge_amount' => (string) Money::round($r['sc']), 'tax_amount' => (string) Money::round($r['tax']),
                'total_amount' => (string) Money::round($r['total']),
                'promotion_name' => $line->promotion_name, 'promotion_discount' => (string) Money::of($line->promotion_discount ?? '0'),
            ]);
        }
        foreach ($result['taxes'] as $row) {
            BillTax::create(['bill_id' => $bill->id] + array_map(fn ($v) => $v instanceof BigDecimal ? (string) $v : $v, $row));
        }
        Audit::created($bill, $branch->id);

        $this->pos->transition($order, 'billed');
        $this->pos->saveOrder($order, 'billed');

        return $bill;
    }

    /**
     * Take payments on an issued bill (m4-spec §5.3). Each entry: method, amount, tendered?, reference?.
     * $extra is stored on every payment row (offline sync: device_id, shift_id, is_offline).
     *
     * @return list<Payment>
     */
    public function takePayments(Branch $branch, Order $order, Bill $bill, array $payments, User $user, array $extra = [], ?string $splitId = null): array
    {
        if ($bill->status !== 'issued') {
            throw new RuleViolation('bill_not_payable', 'This bill is already paid or void.');
        }
        $balance = Money::of($bill->balance_due);
        // M10c §c2: a split bill is paid part by part; offline sync (no part) lands in the conflict queue.
        $split = $this->splitFor($bill, $splitId);
        if ($split) {
            if ($split->status !== 'issued') {
                throw new RuleViolation('split_not_payable', 'This part is already paid.', 409);
            }
            $balance = Money::of($split->balance_due);
            $extra['bill_split_id'] = $split->id;
        }
        $total = Money::sum(array_map(fn ($p) => Money::of($p['amount']), $payments));
        if ($total->isGreaterThan($balance)) {
            throw new RuleViolation('payment_exceeds_balance', "Payments total {$total} but only {$balance} is due.");
        }

        // M10 H1: online cash needs the user's open shift; card joins it when there is one. Offline sync resolves its own.
        if (! array_key_exists('shift_id', $extra)) {
            $hasCash = in_array('cash', array_column($payments, 'method'), true);
            $extra['shift_id'] = ($hasCash ? $this->shifts->requireOpen($user, $branch) : $this->shifts->openFor($user, $branch))?->id;
        }
        $created = [];
        foreach ($payments as $p) {
            $amount = Money::round(Money::of($p['amount']));
            $cash = $p['method'] === 'cash';
            $tendered = $cash ? Money::round(Money::of($p['tendered'] ?? $amount)) : null;
            if ($cash && $tendered->isLessThan($amount)) {
                throw new RuleViolation('tendered_too_low', 'Cash tendered is less than the amount.');
            }
            $payment = Payment::create([
                'business_id' => $bill->business_id, 'branch_id' => $branch->id, 'order_id' => $order->id, 'bill_id' => $bill->id,
                'method' => $p['method'], 'amount' => (string) $amount,
                'tendered' => $tendered ? (string) $tendered : null, 'change_due' => $tendered ? (string) $tendered->minus($amount) : null,
                'reference' => $cash ? null : $p['reference'], 'status' => 'completed',
                'received_by' => $user->id, 'received_at' => now(),
            ] + $extra);
            Audit::created($payment, $branch->id);
            $created[] = $payment;
        }
        $this->applyTotals($bill, $order, $total, $user->id, $split?->id);

        return $created;
    }

    /** The live part a payment goes to: required (422) when the bill is split, refused when it is not. */
    private function splitFor(Bill $bill, ?string $splitId): ?BillSplit
    {
        $live = BillSplit::query()->where('bill_id', $bill->id)->where('status', '!=', 'void')->lockForUpdate()->get()->keyBy('id');
        if ($live->isEmpty()) {
            if ($splitId !== null) {
                throw new RuleViolation('bill_not_split', 'This bill is not split.', 422);
            }

            return null;
        }
        if ($splitId === null) {
            throw new RuleViolation('split_required', 'This bill is split: choose the part to pay.', 422);
        }

        return $live->get($splitId) ?? throw new RuleViolation('split_not_found', 'This part is not on the bill.', 422);
    }

    /** Move paid totals by $delta (negative on void); settle the bill and order when nothing is due. */
    public function applyTotals(Bill $bill, Order $order, BigDecimal $delta, string $userId, ?string $splitId = null): void
    {
        if ($splitId !== null) {
            $split = BillSplit::query()->where('bill_id', $bill->id)->lockForUpdate()->findOrFail($splitId);
            $paid = Money::of($split->paid_total)->plus($delta);
            $split->fill(['paid_total' => (string) $paid, 'balance_due' => (string) Money::of($split->grand_total)->minus($paid)]);
            $split->status = Money::of($split->balance_due)->isZero() ? 'paid' : 'issued';
            $split->save();
        }
        $oldBill = ['paid_total' => $bill->paid_total, 'balance_due' => $bill->balance_due, 'status' => $bill->status];
        $paid = Money::of($bill->paid_total)->plus($delta);
        $bill->paid_total = (string) $paid;
        $bill->balance_due = (string) Money::of($bill->grand_total)->minus($paid);
        if (Money::of($bill->balance_due)->isZero()) {
            $bill->status = 'paid';
        }
        $bill->save();
        Audit::record('payment_applied', $bill, $oldBill, ['paid_total' => $bill->paid_total, 'balance_due' => $bill->balance_due, 'status' => $bill->status], $bill->branch_id);

        $order->paid_total = (string) Money::of($order->paid_total)->plus($delta);
        if ($bill->status === 'paid') {
            $this->pos->transition($order, 'paid');
            $order->fill(['closed_at' => now(), 'closed_by' => $userId]);
            $this->pos->releaseTable($order->table_id);
        }
        $this->pos->saveOrder($order, $bill->status === 'paid' ? 'paid' : 'payment_taken');
        // M7: the single stock-deduction point (online pay, offline payment.cash, accepted total_mismatch). Savepoint inside.
        if ($order->status === 'paid') {
            $this->inventory->deductForOrderSafely($order, $userId);
            $this->loyalty->earnForOrderSafely($order, $userId); // M12a decision 2, own savepoint
            if ($order->kiosk_id !== null) {
                app(KioskService::class)->paid(Branch::query()->findOrFail($order->branch_id), $order); // M13c decision 4
            }
            // M14b `order.paid` webhook: amounts only, no customer details. Queued after commit.
            app(Webhooks::class)->emit('order.paid', ['order_id' => $order->id, 'order_number' => $order->order_number,
                'branch_id' => $order->branch_id, 'business_date' => substr((string) $order->business_date, 0, 10), 'order_type' => $order->order_type,
                'grand_total' => Money::str(Money::of($order->grand_total)), 'paid_total' => Money::str(Money::of($order->paid_total)), 'currency' => $order->currency_code]);
        }
    }
}
