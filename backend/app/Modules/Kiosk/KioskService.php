<?php

namespace App\Modules\Kiosk;

use App\Core\Http\RuleViolation;
use App\Modules\Business\Branch;
use App\Modules\Kitchen\KitchenService;
use App\Modules\Online\OnlineService;
use App\Modules\Pos\BillController;
use App\Modules\Pos\Money;
use App\Modules\Pos\Order;
use App\Modules\Pos\OrderActions;
use App\Modules\Pos\OrderLine;
use App\Modules\Pos\PosService;
use App\Modules\Qr\QrService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * M13c self-service kiosk (docs/m13-spec.md §c). Prices only from PosService::addLines on channel `kiosk`; the kiosk never takes
 * payment (decision 3). Kitchen routing per branch (decision 4). Money via Pos\Money (BigDecimal).
 */
class KioskService
{
    /** Hard cap on one kiosk order (LKR), same as online. */
    public const MAX_ORDER_VALUE = OnlineService::MAX_ORDER_VALUE;

    public function __construct(private PosService $pos, private OrderActions $actions, private QrService $qr, private KitchenService $kitchen) {}

    public static function settings(Branch $branch): KioskSettings
    {
        return KioskSettings::query()->find($branch->id)
            ?? new KioskSettings(KioskSettings::DEFAULTS + ['branch_id' => $branch->id, 'business_id' => $branch->business_id]);
    }

    /** Decision 1: rotates the token; the plain token is returned once and never stored. */
    public function pair(Kiosk $kiosk): string
    {
        $token = Str::random(48);
        $kiosk->fill(['token_hash' => self::hash($token), 'paired_at' => now()->utc()]);

        return $token;
    }

    /** The active, paired kiosk of an active branch, or null (the caller answers 401 without detail). */
    public function byToken(?string $token): ?Kiosk
    {
        if (! is_string($token) || $token === '' || strlen($token) > 100) {
            return null;
        }
        $kiosk = Kiosk::query()->where('token_hash', self::hash($token))->first();
        if (! $kiosk || $kiosk->status !== 'active') {
            return null;
        }
        $branch = Branch::query()->find($kiosk->branch_id);

        return $branch && $branch->status === 'active' ? $kiosk : null;
    }

    /** Decision 1: at most one write a minute. */
    public function touch(Kiosk $kiosk): void
    {
        if ($kiosk->last_seen_at === null || $kiosk->last_seen_at->lt(now()->subMinute())) {
            Kiosk::query()->whereKey($kiosk->id)->update(['last_seen_at' => now()->utc()]);
        }
    }

    /** POST quote: the same pricing as an order, always rolled back. */
    public function quote(Branch $branch, Kiosk $kiosk, array $data): array
    {
        $db = PosService::db();
        $db->beginTransaction();
        try {
            [$order, $lines] = $this->build($branch, $kiosk, $data);

            return ['lines' => array_map(fn (OrderLine $l) => self::line($l), $lines), 'totals' => self::totals($order)];
        } finally {
            $db->rollBack();
        }
    }

    /** POST order: idempotent on (kiosk, key). Unpaid; `on_place` sends to the kitchen now. */
    public function place(Branch $branch, Kiosk $kiosk, array $data): array
    {
        if ($existing = $this->byKey($kiosk, $data['idempotency_key'])) {
            return self::placed($existing);
        }
        try {
            $ko = PosService::db()->transaction(function () use ($branch, $kiosk, $data) {
                [$order, $lines] = $this->build($branch, $kiosk, $data);
                $order->save();
                $ko = KioskOrder::query()->create([
                    'business_id' => $branch->business_id, 'branch_id' => $branch->id, 'kiosk_id' => $kiosk->id, 'order_id' => $order->id,
                    'dining' => $data['dining'], 'customer_first_name' => $data['name'] !== null ? OnlineService::firstName($data['name']) : null,
                    'idempotency_key' => $data['idempotency_key'],
                ]);
                if (self::settings($branch)->send_to_kitchen === 'on_place') {
                    $this->sendToKitchen($branch, $order, $ko);
                }
                // Decision 5: ids and number only, no customer name.
                $this->kitchen->broadcast($branch, 'kiosk.order.created', fn () => ['kiosk_order_id' => $ko->id, 'order_id' => $order->id,
                    'order_number' => $order->order_number, 'kiosk_id' => $kiosk->id], 'foh');
                Log::info('kiosk.place', ['kiosk_id' => $kiosk->id, 'order_id' => $order->id, 'lines' => count($lines), 'value' => $order->grand_total]);

                return $ko;
            });
        } catch (UniqueConstraintViolationException $e) {
            $ko = $this->byKey($kiosk, $data['idempotency_key']) ?? throw $e;
        }

        return self::placed($ko);
    }

    /** Hook from OrderActions::applyTotals when a kiosk order becomes paid (decision 4, `on_payment`). Inside the payment transaction. */
    public function paid(Branch $branch, Order $order): void
    {
        $ko = KioskOrder::query()->where('order_id', $order->id)->lockForUpdate()->first();
        if ($ko && $ko->kitchen_sent_at === null) {
            $this->sendToKitchen($branch, $order, $ko);
        }
    }

    /**
     * Decision 4: cancel unpaid kiosk orders older than the branch timeout, in the current tenant. Never a paid or part-paid order,
     * and never one already in the kitchen (staff cancel those on the POS). Returns how many were cancelled.
     */
    public function cancelUnpaid(): int
    {
        $n = 0;
        $branches = Branch::query()->whereIn('id', Order::query()->whereNotNull('kiosk_id')->whereIn('status', ['open', 'billed'])->select('branch_id'))->get();
        foreach ($branches as $branch) {
            $cutoff = now()->subMinutes(self::settings($branch)->unpaid_timeout_min);
            $ids = Order::query()->where('branch_id', $branch->id)->whereNotNull('kiosk_id')->whereIn('status', ['open', 'billed'])
                ->where('paid_total', 0)->where('created_at', '<', $cutoff)->pluck('id');
            foreach ($ids as $id) {
                $n += PosService::db()->transaction(function () use ($id) {
                    $order = Order::query()->lockForUpdate()->find($id);
                    $ko = KioskOrder::query()->where('order_id', $id)->first();
                    $bill = $order?->liveBill();
                    if (! $order || ! in_array($order->status, ['open', 'billed'], true) || $ko?->kitchen_sent_at !== null
                        // Sent from the POS after a hold/resume: the kitchen has it, staff must cancel.
                        || $order->lines()->whereNotIn('kitchen_status', ['pending', 'cancelled'])->exists()
                        || ! Money::of($order->paid_total)->isZero() || ($bill && $bill->payments()->where('status', 'completed')->exists())) {
                        return 0;
                    }
                    $reason = 'Not paid at the counter in time (kiosk)';
                    if ($bill) {
                        BillController::voidBill($bill, null, $reason);
                    }
                    $this->pos->transition($order, 'cancelled', $reason);
                    $order->fill(['cancelled_at' => now(), 'cancel_reason' => $reason]);
                    $this->pos->saveOrder($order, 'kiosk_expired');

                    return 1;
                });
            }
        }

        return $n;
    }

    // ---- helpers ----

    /** @return array{Order, list<OrderLine>} Not saved after the totals (the caller saves or rolls back). */
    private function build(Branch $branch, Kiosk $kiosk, array $data): array
    {
        $order = $this->actions->open($branch, [
            'order_type' => $data['dining'] === 'eat_in' ? 'dine_in' : 'takeaway', 'kiosk_id' => $kiosk->id,
            'customer_name' => $data['name'] !== null ? trim($data['name']) : null,
        ]);
        $inputs = $this->qr->resolveLines($branch, $data['lines'], 'kiosk_item_unavailable');
        $lines = $this->pos->addLines($branch, $order, $inputs, 'lines', ['source' => 'kiosk', 'approved_at' => now()], channel: 'kiosk');
        $this->pos->refreshTotals($branch, $order);
        if (Money::of($order->grand_total)->isGreaterThan(Money::of(self::MAX_ORDER_VALUE))) {
            throw new RuleViolation('kiosk_order_too_large', 'This order is too large for the kiosk. Please order at the counter.', 422,
                ['max' => self::MAX_ORDER_VALUE]);
        }

        return [$order, $lines];
    }

    private function sendToKitchen(Branch $branch, Order $order, KioskOrder $ko): void
    {
        // Aegis M13c L3: a held order is not sent, so it is not marked; the paid hook or staff send it later.
        if ($order->held_at !== null) {
            return;
        }
        $this->kitchen->send($branch, $order, null);
        $ko->kitchen_sent_at = now()->utc();
        $ko->save();
    }

    private function byKey(Kiosk $kiosk, string $key): ?KioskOrder
    {
        return KioskOrder::query()->where('kiosk_id', $kiosk->id)->where('idempotency_key', $key)->first();
    }

    /** Decision 3: the number (big on screen) and the total to pay at the counter. */
    public static function placed(KioskOrder $ko): array
    {
        $order = $ko->order;

        return ['order_number' => $order->order_number, 'dining' => $ko->dining, 'status' => 'awaiting_payment',
            'totals' => self::totals($order), 'placed_at' => $ko->created_at->toIso8601String()];
    }

    public static function totals(Order $order): array
    {
        return ['subtotal' => Money::str($order->subtotal), 'discount_total' => Money::str($order->discount_total),
            'service_charge_total' => Money::str($order->service_charge_total), 'tax_total' => Money::str($order->tax_total),
            'grand_total' => Money::str($order->grand_total)];
    }

    private static function line(OrderLine $l): array
    {
        return [
            'name' => $l->item_name, 'variant' => $l->variant_name, 'qty' => (int) $l->quantity,
            'modifiers' => $l->modifiers->pluck('option_name')->values()->all(), 'components' => $l->components->pluck('name')->values()->all(),
            'note' => $l->note, 'price' => Money::str($l->line_subtotal),
            'promotion' => $l->promotion_id === null ? null : ['name' => $l->promotion_name, 'discount' => Money::str($l->promotion_discount)],
        ];
    }

    public static function hash(string $token): string
    {
        return hash_hmac('sha256', 'kiosk|'.$token, (string) config('app.key'));
    }
}
