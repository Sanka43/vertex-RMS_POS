<?php

namespace App\Modules\Customers;

use App\Core\Audit\Audit;
use App\Core\Http\RuleViolation;
use App\Modules\Pos\Money;
use App\Modules\Pos\Order;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Loyalty ledger rules (docs/m12-spec.md decision 2). Every change goes through post(), which writes the
 * append-only row and moves customers.points_balance under the customer row lock.
 */
class LoyaltyService
{
    /** reverse rows carry one of these reasons so earn reversals and redemption releases are told apart. */
    public const REVERSE_EARN = 'earn_reversed';

    public const RELEASE_REDEEM = 'redeem_released';

    private const PAID = "('paid','partially_refunded','refunded')";

    public function program(string $businessId): ?LoyaltyProgram
    {
        return LoyaltyProgram::query()->where('business_id', $businessId)->first();
    }

    public function enabledProgram(string $businessId): LoyaltyProgram
    {
        $p = $this->program($businessId);
        if (! $p?->is_enabled) {
            throw new RuleViolation('loyalty_disabled', 'Loyalty is not switched on for this business.', 422);
        }

        return $p;
    }

    /** Write one ledger row and move the balance. $points is signed. Refuses a negative balance. */
    public function post(string $customerId, string $type, int $points, array $attrs = []): LoyaltyTransaction
    {
        $c = Customer::query()->lockForUpdate()->findOrFail($customerId);
        $after = $c->points_balance + $points;
        if ($after < 0) {
            throw new RuleViolation('loyalty_insufficient_points', 'The customer does not have enough points.', 422,
                ['points_balance' => $c->points_balance]);
        }
        $row = LoyaltyTransaction::create($attrs + ['business_id' => $c->business_id, 'customer_id' => $c->id, 'type' => $type,
            'points' => $points, 'balance_after' => $after]);
        $c->forceFill(['points_balance' => $after])->save();

        return $row;
    }

    /** Rolling 12-month paid spend (net of refunds) of a customer, the tier basis. */
    public function rollingSpend(string $customerId): BigDecimal
    {
        $v = DB::connection('tenant')->table('orders')->where('customer_id', $customerId)->whereRaw('status IN '.self::PAID)
            ->where('business_date', '>=', now()->subMonths(12)->toDateString())->selectRaw('coalesce(sum(grand_total - refunded_total), 0) AS s')->value('s');

        return Money::of($v);
    }

    /** Highest tier whose min_spend the spend reaches. */
    public function tierFor(LoyaltyProgram $p, BigDecimal $spend): ?LoyaltyTier
    {
        return $p->tiers()->get()->filter(fn (LoyaltyTier $t) => Money::of($t->min_spend)->isLessThanOrEqualTo($spend))->last();
    }

    /** Same hook as stock deduction: a loyalty error never rolls back the payment. */
    public function earnForOrderSafely(Order $order, string $userId): void
    {
        if ($order->customer_id === null) {
            return;
        }
        try {
            DB::connection('tenant')->transaction(fn () => $this->earnForOrder($order, $userId));
        } catch (Throwable $e) {
            report($e);
            Audit::record('loyalty.earn_failed', $order, null, ['error' => class_basename($e), 'message' => Str::limit($e->getMessage(), 200)], $order->branch_id);
        }
    }

    /** Earn = floor(net ÷ earn_per_lkr) × tier multiplier (floored). Net = subtotal − discounts, before service charge/tax. Once per order. */
    public function earnForOrder(Order $order, string $userId): int
    {
        $p = $this->program($order->business_id);
        if (! $p?->is_enabled || $order->customer_id === null) {
            return 0;
        }
        if (LoyaltyTransaction::query()->where('order_id', $order->id)->where('type', 'earn')->exists()) {
            return 0;
        }
        $customer = Customer::query()->lockForUpdate()->find($order->customer_id);
        if (! $customer || $customer->status !== 'active') {
            return 0;
        }
        $tier = $this->tierFor($p, $this->rollingSpend($customer->id));
        if ($customer->loyalty_tier_id !== $tier?->id) {
            $customer->forceFill(['loyalty_tier_id' => $tier?->id])->save();
        }
        $net = Money::of($order->subtotal)->minus(Money::of($order->discount_total));
        $base = $net->dividedBy(Money::of($p->earn_per_lkr), 0, RoundingMode::Down);
        $points = $base->multipliedBy(Money::of($tier?->multiplier ?? '1'))->toScale(0, RoundingMode::Down)->toInt();
        if ($points <= 0) {
            return 0;
        }
        $this->post($customer->id, 'earn', $points, ['order_id' => $order->id, 'created_by' => $userId,
            'reason' => $tier ? "Tier {$tier->name} ×{$tier->multiplier}" : null]);

        return $points;
    }

    /**
     * After a refund: points earned on what is no longer paid are reversed (capped at the balance); a full refund
     * also gives back the points redeemed on the order. Caller holds the order lock.
     */
    public function reverseForRefund(Order $order, string $userId): void
    {
        if ($order->customer_id === null) {
            return;
        }
        $rows = LoyaltyTransaction::query()->where('order_id', $order->id)->get();
        $earned = (int) $rows->where('type', 'earn')->sum('points');
        if ($earned > 0) {
            $paid = Money::of($order->paid_total);
            $left = $paid->minus(Money::of($order->refunded_total));
            $keep = $paid->isZero() ? 0 : BigDecimal::of($earned)->multipliedBy($left)->dividedBy($paid, 0, RoundingMode::Down)->toInt();
            $reversed = -(int) $rows->where('type', 'reverse')->where('reason', self::REVERSE_EARN)->sum('points');
            $due = $earned - $keep - $reversed;
            $balance = (int) Customer::query()->lockForUpdate()->whereKey($order->customer_id)->value('points_balance');
            $due = min($due, $balance);
            if ($due > 0) {
                $this->post($order->customer_id, 'reverse', -$due, ['order_id' => $order->id, 'created_by' => $userId, 'reason' => self::REVERSE_EARN]);
            }
        }
        $redeemed = -(int) $rows->where('type', 'redeem')->sum('points');
        $released = (int) $rows->where('type', 'reverse')->where('reason', self::RELEASE_REDEEM)->sum('points');
        if ($order->status === 'refunded' && $redeemed - $released > 0) {
            $this->post($order->customer_id, 'reverse', $redeemed - $released, ['order_id' => $order->id, 'created_by' => $userId, 'reason' => self::RELEASE_REDEEM]);
        }
    }

    /**
     * POS redemption on an open order: points → fixed LKR discount, capped at max_redeem_percent of the bill
     * (after line, promotion and manual order discounts) = $base.
     * Caller holds the order lock, releases any earlier redemption first, refreshes totals and saves the order.
     */
    public function redeem(Order $order, int $points, BigDecimal $base, string $userId): void
    {
        if ($order->customer_id === null) {
            throw new RuleViolation('customer_required', 'Attach a customer before redeeming points.', 422);
        }
        $p = $this->enabledProgram($order->business_id);
        $customer = Customer::query()->lockForUpdate()->findOrFail($order->customer_id);
        if ($customer->status !== 'active') {
            throw new RuleViolation('customer_inactive', 'This customer is not active.', 422);
        }
        if ($points < max(1, $p->min_redeem_points) || $points > $customer->points_balance) {
            throw new RuleViolation('loyalty_insufficient_points', "Redeem between {$p->min_redeem_points} points and the customer's balance.", 422,
                ['points_balance' => $customer->points_balance, 'min_redeem_points' => $p->min_redeem_points]);
        }
        $value = Money::round(Money::of($p->point_value_lkr)->multipliedBy($points));
        $cap = Money::round($base->multipliedBy(Money::of($p->max_redeem_percent))->dividedBy(100, 2, RoundingMode::Down));
        if ($value->isGreaterThan($cap)) {
            throw new RuleViolation('loyalty_redeem_cap', "At most {$p->max_redeem_percent}% of the bill can be paid with points.", 422,
                ['max_value' => (string) $cap, 'max_points' => $cap->dividedBy(Money::of($p->point_value_lkr), 0, RoundingMode::Down)->toInt()]);
        }
        $this->post($customer->id, 'redeem', -$points, ['order_id' => $order->id, 'created_by' => $userId]);
        $order->forceFill(['loyalty_points_redeemed' => $points, 'loyalty_discount' => (string) $value]);
    }

    /** Give back the points held by an order's redemption (removed, order cancelled or merged away). */
    public function release(Order $order, string $userId): void
    {
        if ((int) $order->loyalty_points_redeemed === 0) {
            return;
        }
        $this->post($order->customer_id, 'reverse', (int) $order->loyalty_points_redeemed,
            ['order_id' => $order->id, 'created_by' => $userId, 'reason' => self::RELEASE_REDEEM]);
        $order->forceFill(['loyalty_points_redeemed' => 0, 'loyalty_discount' => '0.00']);
    }
}
