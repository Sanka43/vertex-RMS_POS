<?php

namespace App\Modules\Online;

use App\Core\Audit\Audit;
use App\Core\Http\RuleViolation;
use App\Modules\Business\Branch;
use App\Modules\Customers\CustomerService;
use App\Modules\Integrations\Notifier;
use App\Modules\Kitchen\KitchenService;
use App\Modules\Pos\BillController;
use App\Modules\Pos\Money;
use App\Modules\Pos\Order;
use App\Modules\Pos\OrderActions;
use App\Modules\Pos\OrderLine;
use App\Modules\Pos\PosService;
use App\Modules\Qr\QrService;
use App\Modules\Staff\Employee;
use App\Modules\Users\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * M13b online ordering (docs/m13-spec.md §b). Prices come only from PosService::addLines on channel `online`;
 * the public side never marks anything paid (decision 6). Money via Pos\Money (BigDecimal).
 */
class OnlineService
{
    /** Hard cap on one online order (LKR), like QrService::MAX_ORDER_VALUE. */
    public const MAX_ORDER_VALUE = '100000.00';

    public function __construct(private PosService $pos, private OrderActions $actions, private QrService $qr, private KitchenService $kitchen, private OnlinePresenter $present) {}

    public function settings(Branch $branch): ?OnlineSettings
    {
        return OnlineSettings::query()->find($branch->id);
    }

    /** Decision 1: the store takes orders only when the branch is active, online ordering is on and it is accepting. */
    public static function isOpen(Branch $branch, OnlineSettings $s): bool
    {
        return $branch->status === 'active' && $s->enabled && $s->accepting_orders && ($s->pickup_enabled || $s->delivery_enabled);
    }

    /** POST quote: the same pricing as an order, inside a transaction that is always rolled back. */
    public function quote(Branch $branch, OnlineSettings $s, array $data): array
    {
        $db = PosService::db();
        $db->beginTransaction();
        try {
            [$order, $lines] = $this->build($branch, $s, $data);

            return $this->present->quote($order, $lines);
        } finally {
            $db->rollBack();
        }
    }

    /** POST order: idempotent on (branch, idempotency_key); replays return the first answer, tracking token included. */
    public function place(Branch $branch, OnlineSettings $s, array $data, ?string $ip): array
    {
        $existing = $this->byKey($branch, $data['idempotency_key']);
        if ($existing) {
            return $this->present->placed($existing);
        }

        try {
            $online = PosService::db()->transaction(function () use ($branch, $s, $data, $ip) {
                [$order, $lines, $zone] = $this->build($branch, $s, $data);
                $order->save();
                $token = Str::random(40);
                $online = OnlineOrder::query()->create([
                    'business_id' => $branch->business_id, 'branch_id' => $branch->id, 'order_id' => $order->id,
                    'fulfilment' => $data['fulfilment'], 'delivery_zone_id' => $zone?->id, 'online_status' => 'pending',
                    'customer_first_name' => self::firstName($data['name']), 'customer_phone' => $order->customer_phone,
                    'idempotency_key' => $data['idempotency_key'], 'tracking_token_hash' => self::hash($token),
                    'tracking_token_encrypted' => $token, 'ip_address' => $ip,
                ]);
                $this->event($online, 'placed', null, 'pending', null, null);
                // Decision 8: staff hint on the branch front-of-house channel (ids only); the queue refetches.
                $this->kitchen->broadcast($branch, 'online.order.created', fn () => ['online_order_id' => $online->id, 'order_id' => $order->id,
                    'order_number' => $order->order_number, 'fulfilment' => $online->fulfilment], 'foh');
                Log::info('online.place', ['online_order_id' => $online->id, 'ip' => $ip, 'lines' => count($lines), 'value' => $order->grand_total]);

                return $online;
            });
        } catch (UniqueConstraintViolationException $e) {
            $online = $this->byKey($branch, $data['idempotency_key']) ?? throw $e;
        }

        return $this->present->placed($online);
    }

    public function byToken(string $token): ?OnlineOrder
    {
        return strlen($token) > 100 ? null : OnlineOrder::query()->where('tracking_token_hash', self::hash($token))->first();
    }

    /** Decision 5: one step on the flow; accept sends to the kitchen, reject/cancel cancels the POS order. */
    public function transition(User $user, Branch $branch, string $id, string $to, ?string $reason): OnlineOrder
    {
        return PosService::db()->transaction(function () use ($user, $branch, $id, $to, $reason) {
            $online = $this->lock($branch, $id);
            $from = $online->online_status;
            if (! in_array($to, $online->next(), true)) {
                throw new RuleViolation('online_invalid_transition', "An order that is {$from} cannot become {$to}.", 409,
                    ['from' => $from, 'to' => $to, 'allowed' => $online->next()]);
            }
            if (in_array($to, OnlineOrder::NEEDS_REASON, true) && trim((string) $reason) === '') {
                throw ValidationException::withMessages(['reason' => 'Give a reason.']);
            }
            $s = $this->settings($branch);
            $order = $this->pos->lockOrder($branch, $online->order_id, null);

            if ($to === 'accepted') {
                $this->pos->requireStatus($order, ['open', 'billed'], 'order_not_open', 'This order is no longer open.');
                $minutes = $online->fulfilment === 'delivery' ? ($s?->delivery_minutes ?? 45) : ($s?->pickup_prep_minutes ?? 20);
                $online->eta_at = now()->addMinutes($minutes)->utc();
                if ($order->held_at === null) {
                    $this->kitchen->send($branch, $order, $user);
                }
                $this->pos->saveOrder($order, 'online_accepted');
            }
            if (in_array($to, OnlineOrder::NEEDS_REASON, true)) {
                $this->cancelOrder($branch, $order, $user, $reason);
                $online->reason = $reason;
            }

            $online->online_status = $to;
            Audit::saveWithTrail($online, $branch->id);
            $this->event($online, 'status', $from, $to, $reason, $user);
            app(Notifier::class)->event('online_order_status', "Online order {$order->order_number}: {$to}", "Online order {$order->order_number} went from {$from} to {$to}.",
                ['online_order_id' => $online->id, 'order_id' => $order->id, 'order_number' => $order->order_number, 'from' => $from, 'to' => $to], $branch->id);

            return $online;
        });
    }

    /** Decision 7: an active employee of this branch on an open delivery order; null clears the rider. */
    public function assignRider(User $user, Branch $branch, string $id, ?string $employeeId): OnlineOrder
    {
        return PosService::db()->transaction(function () use ($user, $branch, $id, $employeeId) {
            $online = $this->lock($branch, $id);
            if ($online->fulfilment !== 'delivery' || ! in_array($online->online_status, OnlineOrder::OPEN, true)) {
                throw new RuleViolation('online_rider_not_allowed', 'A rider can only be set on an open delivery order.', 409);
            }
            if ($employeeId !== null) {
                $employee = Employee::query()->where('business_id', $branch->business_id)->find($employeeId);
                if (! $employee || $employee->employment_status !== 'active' || ! in_array($branch->id, $employee->branchIds(), true)) {
                    throw ValidationException::withMessages(['employee_id' => 'Choose an active employee of this branch.']);
                }
            }
            $online->rider_employee_id = $employeeId;
            $online->rider_assigned_at = $employeeId === null ? null : now()->utc();
            Audit::saveWithTrail($online, $branch->id);
            $this->event($online, 'rider', $online->online_status, $online->online_status, null, $user, $employeeId);

            return $online;
        });
    }

    // ---- helpers ----

    /**
     * Decision 3–4 checks, then an open POS order priced on channel `online`. Not saved after the totals (the caller saves or rolls back).
     *
     * @return array{Order, list<OrderLine>, ?DeliveryZone}
     */
    private function build(Branch $branch, OnlineSettings $s, array $data): array
    {
        if (! self::isOpen($branch, $s)) {
            throw new RuleViolation('online_store_closed', 'This restaurant is not taking online orders right now.', 423);
        }
        $delivery = $data['fulfilment'] === 'delivery';
        if (! ($delivery ? $s->delivery_enabled : $s->pickup_enabled)) {
            throw new RuleViolation($delivery ? 'online_delivery_disabled' : 'online_pickup_disabled',
                $delivery ? 'Delivery is not available right now.' : 'Pickup is not available right now.', 422);
        }
        $zone = null;
        if ($delivery) {
            $zone = DeliveryZone::query()->where('branch_id', $branch->id)->find($data['zone_id'] ?? null);
            if (! $zone || $zone->status !== 'active') {
                throw new RuleViolation('online_zone_inactive', 'We do not deliver to this area right now.', 422);
            }
        }
        $phone = CustomerService::normalisePhone($data['phone'] ?? null);

        $order = $this->actions->open($branch, [
            'order_type' => $data['fulfilment'], 'customer_name' => trim($data['name']), 'customer_phone' => $phone,
            'note' => QrService::cleanNote($data['notes'] ?? null),
            'pickup_at' => $delivery ? null : now()->addMinutes($s->pickup_prep_minutes)->utc(),
            'delivery_address' => $delivery ? trim($data['address']) : null,
            'delivery_fee' => $zone ? Money::str($zone->delivery_fee) : '0',
        ]);
        $inputs = $this->qr->resolveLines($branch, $data['lines'], 'online_item_unavailable');
        $lines = $this->pos->addLines($branch, $order, $inputs, 'lines', ['source' => 'online', 'approved_at' => now()], channel: 'online');
        $result = $this->pos->refreshTotals($branch, $order);

        $minimum = Money::of($zone?->minimum_order ?? $s->minimum_order);
        $subtotal = Money::of($result['totals']['subtotal']);
        if ($subtotal->isLessThan($minimum)) {
            throw new RuleViolation('online_below_minimum', 'Add a little more to reach the minimum order.', 422,
                ['minimum' => Money::str($minimum), 'subtotal' => Money::str($subtotal)]);
        }
        if (Money::of($order->grand_total)->isGreaterThan(Money::of(self::MAX_ORDER_VALUE))) {
            throw new RuleViolation('online_order_too_large', 'This order is too large to place online. Please call the restaurant.', 422,
                ['max' => self::MAX_ORDER_VALUE]);
        }

        return [$order, $lines, $zone];
    }

    /** Same rules as OrderController::cancel: open or billed, nothing paid. */
    private function cancelOrder(Branch $branch, Order $order, User $user, string $reason): void
    {
        $bill = $order->liveBill();
        if (! in_array($order->status, ['open', 'billed'], true) || ($bill && $bill->payments()->where('status', 'completed')->exists())) {
            throw new RuleViolation('order_not_cancellable', 'This order can no longer be cancelled.', 409);
        }
        if ($bill) {
            BillController::voidBill($bill, $user->id, $reason);
        }
        $this->pos->transition($order, 'cancelled', $reason);
        $this->kitchen->cancelLines($branch, $order->lines()->pluck('id'), $user);
        $order->fill(['cancelled_at' => now(), 'cancelled_by' => $user->id, 'cancel_reason' => $reason]);
        $this->pos->saveOrder($order, 'cancelled');
    }

    private function lock(Branch $branch, string $id): OnlineOrder
    {
        $online = OnlineOrder::query()->where('branch_id', $branch->id)->lockForUpdate()->find($id);
        if (! $online) {
            throw new RuleViolation('not_found', 'Online order not found.', 404);
        }

        return $online;
    }

    private function byKey(Branch $branch, string $key): ?OnlineOrder
    {
        return OnlineOrder::query()->where('branch_id', $branch->id)->where('idempotency_key', $key)->first();
    }

    private function event(OnlineOrder $o, string $type, ?string $from, ?string $to, ?string $reason, ?User $user, ?string $rider = null): void
    {
        OnlineOrderEvent::query()->create(['branch_id' => $o->branch_id, 'online_order_id' => $o->id, 'type' => $type, 'from_status' => $from,
            'to_status' => $to, 'reason' => $reason, 'rider_employee_id' => $rider, 'user_id' => $user?->id]);
    }

    public static function firstName(string $name): string
    {
        return mb_substr(preg_split('/\s+/u', trim($name))[0] ?? '', 0, 40);
    }

    public static function hash(string $token): string
    {
        return hash_hmac('sha256', $token, (string) config('app.key'));
    }
}
