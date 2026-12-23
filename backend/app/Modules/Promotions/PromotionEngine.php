<?php

namespace App\Modules\Promotions;

use App\Modules\Business\Branch;
use App\Modules\Pos\Money;
use Brick\Math\BigDecimal;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * M10c §c3: picks the promotion for a new order line, server-side only.
 * Best single promotion per line (largest discount; tie: lowest id), evaluated at the time the line is added,
 * in the branch's time zone (default Asia/Colombo). A daily window may run past midnight: then it belongs to the
 * weekday it started on.
 */
class PromotionEngine
{
    /** @var Collection<int, Promotion> */
    private Collection $candidates;

    private Carbon $local;

    /** @param  list<string>  $itemIds  @param  list<string>  $categoryIds */
    public function __construct(Branch $branch, array $itemIds, array $categoryIds, ?CarbonInterface $at = null)
    {
        $this->local = Carbon::instance($at ?? now())->setTimezone($branch->timezone ?: config('rms.default_timezone'));
        $this->candidates = Promotion::query()
            ->where('business_id', $branch->business_id)->where('active', true)
            ->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $branch->id))
            ->whereHas('targets', fn ($q) => $q->whereIn('menu_item_id', $itemIds)->orWhereIn('menu_category_id', $categoryIds))
            ->with('targets')->orderBy('id')->get()
            ->filter(fn (Promotion $p) => self::runsAt($p, $this->local))->values();
    }

    /** @return array{promotion: Promotion, discount: BigDecimal}|null */
    public function best(string $itemId, ?string $categoryId, BigDecimal $unit, int $qty): ?array
    {
        $best = null;
        foreach ($this->candidates as $p) {
            $hit = $p->targets->contains(fn ($t) => $t->menu_item_id === $itemId || ($categoryId !== null && $t->menu_category_id === $categoryId));
            if (! $hit) {
                continue;
            }
            $discount = self::discount($p, $unit, $qty);
            if ($discount->isZero()) {
                continue;
            }
            // Ordered by id, so on a tie the first (lowest id) stays.
            if ($best === null || $discount->isGreaterThan($best['discount'])) {
                $best = ['promotion' => $p, 'discount' => $discount];
            }
        }

        return $best;
    }

    /** Percent of the line; fixed = LKR off per unit, never more than the unit price (the line cannot go below zero). */
    public static function discount(Promotion $p, BigDecimal $unit, int $qty): BigDecimal
    {
        $line = $unit->multipliedBy($qty);

        return $p->type === 'percent'
            ? BigDecimal::min(Money::mulDiv($line, Money::of($p->value), BigDecimal::of(100)), $line)
            : Money::round(BigDecimal::min(Money::of($p->value), $unit)->multipliedBy($qty));
    }

    public static function runsAt(Promotion $p, Carbon $local): bool
    {
        $day = $local->copy();
        if ($p->time_from !== null) {
            $t = $local->format('H:i:s');
            $from = self::time($p->time_from);
            $to = self::time($p->time_to);
            if ($from < $to) {
                if ($t < $from || $t >= $to) {
                    return false;
                }
            } elseif ($t < $to) {
                $day = $local->copy()->subDay(); // after midnight: the window started yesterday
            } elseif ($t < $from) {
                return false;
            }
        }
        if ($p->weekdays && ! in_array($day->isoWeekday(), array_map('intval', $p->weekdays), true)) {
            return false;
        }
        $date = $day->toDateString();
        if ($p->starts_at !== null && $date < $p->starts_at->toDateString()) {
            return false;
        }

        return $p->ends_at === null || $date <= $p->ends_at->toDateString();
    }

    private static function time(string $v): string
    {
        return strlen($v) === 5 ? "{$v}:00" : substr($v, 0, 8);
    }
}
