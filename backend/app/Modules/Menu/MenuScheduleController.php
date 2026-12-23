<?php

namespace App\Modules\Menu;

use App\Core\Audit\Audit;
use App\Core\Http\ApiResponse;
use App\Modules\Business\Branch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** M10c §c7: read and replace an item's availability schedule. */
class MenuScheduleController
{
    public function __construct(private MenuScope $scope) {}

    public function index(Request $request, MenuItem $item): JsonResponse
    {
        $this->scope->authorizeView($request->user(), $item->business_id);

        return ApiResponse::ok($this->payload($item));
    }

    /** Replaces the full list. Max 50 rows; branch in the item's business; no overlap on the same day + branch. */
    public function update(Request $request, MenuItem $item): JsonResponse
    {
        $this->scope->authorizeManage($request->user(), $item->business_id);
        $rows = $request->validate([
            'schedules' => ['present', 'array', 'max:50'],
            'schedules.*.branch_id' => ['present', 'nullable', 'uuid'],
            'schedules.*.day_of_week' => ['required', 'integer', 'between:0,6'],
            'schedules.*.start_time' => ['required', 'date_format:H:i'],
            'schedules.*.end_time' => ['required', 'date_format:H:i'],
        ])['schedules'];

        $branches = Branch::query()->where('business_id', $item->business_id)->pluck('id')->flip();
        $errors = [];
        foreach ($rows as $i => $r) {
            if ($r['end_time'] <= $r['start_time']) {
                $errors["schedules.{$i}.end_time"] = 'The end time must be after the start time.';
            }
            if ($r['branch_id'] !== null && ! $branches->has($r['branch_id'])) {
                $errors["schedules.{$i}.branch_id"] = 'The selected branch is invalid.';
            }
            foreach (array_slice($rows, 0, $i, true) as $j => $o) {
                if ($o['branch_id'] === $r['branch_id'] && (int) $o['day_of_week'] === (int) $r['day_of_week']
                    && $r['start_time'] < $o['end_time'] && $o['start_time'] < $r['end_time']) {
                    $errors["schedules.{$i}.start_time"] = 'This window overlaps row '.($j + 1).'.';
                }
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        DB::connection('tenant')->transaction(function () use ($item, $rows) {
            $old = $this->payload($item)['schedules'];
            MenuSchedule::query()->where('menu_item_id', $item->id)->delete();
            foreach ($rows as $r) {
                MenuSchedule::query()->create(['menu_item_id' => $item->id] + $r);
            }
            Audit::record('menu_schedule_updated', $item, ['schedules' => array_map(fn ($s) => array_diff_key($s, ['id' => 1]), $old)],
                ['schedules' => array_map(fn ($r) => ['branch_id' => $r['branch_id'], 'day_of_week' => (int) $r['day_of_week'],
                    'start_time' => $r['start_time'], 'end_time' => $r['end_time']], $rows)]);
        });

        return ApiResponse::ok($this->payload($item), 'Schedule saved');
    }

    private function payload(MenuItem $item): array
    {
        $rows = MenuSchedule::query()->where('menu_item_id', $item->id)
            ->orderByRaw('branch_id NULLS FIRST')->orderBy('day_of_week')->orderBy('start_time')->get();

        return ['menu_item_id' => $item->id, 'always_available' => $rows->isEmpty(),
            'schedules' => $rows->map->present()->values()->all()];
    }
}
