<?php

namespace App\Modules\Menu;

use App\Modules\Business\Branch;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * M10c §c7: the one server-side check of "can this item be ordered now" for POS, QR and offline sync.
 * No rows = always available. Otherwise the branch's own rows decide if it has any, else the all-branch rows;
 * available when local time (branch timezone, default Asia/Colombo) is in [start, end) on a matching weekday.
 */
class MenuScheduleService
{
    public function isAvailable(MenuItem|string $item, Branch $branch, ?CarbonInterface $at = null): bool
    {
        $id = $item instanceof MenuItem ? $item->id : $item;

        return ! in_array($id, $this->unavailable($branch, [$id], $at), true);
    }

    /**
     * Ids from $itemIds that are scheduled but outside their window at $at.
     *
     * @param  list<string>  $itemIds
     * @return list<string>
     */
    public function unavailable(Branch $branch, array $itemIds, ?CarbonInterface $at = null): array
    {
        if ($itemIds === []) {
            return [];
        }
        $local = Carbon::instance($at ?? now())->setTimezone($branch->timezone ?: config('rms.default_timezone'));
        $day = $local->dayOfWeek;
        $time = $local->format('H:i:s');

        return MenuSchedule::query()->whereIn('menu_item_id', $itemIds)
            ->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $branch->id))->get()
            ->groupBy('menu_item_id')
            ->filter(function (Collection $rows) use ($branch, $day, $time) {
                $own = $rows->where('branch_id', $branch->id);
                $rows = $own->isNotEmpty() ? $own : $rows->whereNull('branch_id');

                return ! $rows->contains(fn (MenuSchedule $r) => $r->day_of_week === $day
                    && $time >= self::hms($r->start_time) && $time < self::hms($r->end_time));
            })->keys()->values()->all();
    }

    private static function hms(string $t): string
    {
        return strlen($t) === 5 ? "{$t}:00" : substr($t, 0, 8);
    }
}
