<?php

namespace App\Modules\Pos;

use App\Core\Http\RuleViolation;
use App\Modules\Business\Branch;
use App\Modules\Users\User;
use Brick\Math\BigDecimal;
use Illuminate\Support\Carbon;

/**
 * Shift rules shared by payments, refunds and offline sync (docs/m10-spec.md §1).
 * Lock order: order → bill → shift (FOR SHARE here, FOR UPDATE on close), so a close cannot race a cash payment.
 */
class ShiftService
{
    /** The user's open shift on this branch, share-locked; null when none. */
    public function openFor(User $user, Branch $branch): ?Shift
    {
        return Shift::query()->where('branch_id', $branch->id)->where('user_id', $user->id)
            ->where('status', Shift::OPEN)->sharedLock()->first();
    }

    /** H1: cash needs an open shift for the user on this branch. */
    public function requireOpen(User $user, Branch $branch): Shift
    {
        return $this->openFor($user, $branch)
            ?? throw new RuleViolation('shift_required', 'Open a shift before taking or refunding cash.');
    }

    /**
     * Decision 6: an offline payment belongs to the user's shift that was open at the time it happened on the device.
     * If that shift has since closed, the payment still points at it and counts as a post-close adjustment
     * (received_at > closed_at). Falls back to the user's current open shift, then to none.
     */
    public function forOffline(User $user, Branch $branch, ?Carbon $occurredAt): ?string
    {
        if ($occurredAt !== null) {
            $id = Shift::query()->where('branch_id', $branch->id)->where('user_id', $user->id)
                ->where('opened_at', '<=', $occurredAt)
                ->where(fn ($q) => $q->whereNull('closed_at')->orWhere('closed_at', '>=', $occurredAt))
                ->orderByDesc('opened_at')->value('id');
            if ($id) {
                return $id;
            }
        }

        return $this->openFor($user, $branch)?->id;
    }

    /**
     * Cash totals of a shift (decision 4). Payments received after close are post-close adjustments and are
     * reported apart; they never change the stored expected cash.
     *
     * @return array{float: BigDecimal, cash_sales: BigDecimal, cash_refunds: BigDecimal, cash_in: BigDecimal, cash_out: BigDecimal, expected: BigDecimal, post_close: BigDecimal}
     */
    public function totals(Shift $shift, ?Carbon $until = null): array
    {
        $until ??= $shift->closed_at;
        $payments = Payment::query()->where('shift_id', $shift->id)->where('method', 'cash')->where('status', 'completed');
        $cashSales = Money::sum((clone $payments)->when($until, fn ($q) => $q->where('received_at', '<=', $until))->pluck('amount')->all());
        $postClose = $until ? Money::sum((clone $payments)->where('received_at', '>', $until)->pluck('amount')->all()) : Money::of('0');
        $refunds = Money::sum(Refund::query()->where('shift_id', $shift->id)->where('method', 'cash')
            ->when($until, fn ($q) => $q->where('refunded_at', '<=', $until))->pluck('amount')->all());
        $moves = CashMovement::query()->where('shift_id', $shift->id)->when($until, fn ($q) => $q->where('created_at', '<=', $until))->get(['type', 'amount']);
        $in = Money::sum($moves->where('type', 'in')->pluck('amount')->all());
        $out = Money::sum($moves->where('type', 'out')->pluck('amount')->all());
        $float = Money::of($shift->opening_float);

        return [
            'float' => $float, 'cash_sales' => $cashSales, 'cash_refunds' => $refunds, 'cash_in' => $in, 'cash_out' => $out,
            'expected' => $float->plus($cashSales)->minus($refunds)->plus($in)->minus($out), 'post_close' => $postClose,
        ];
    }
}
