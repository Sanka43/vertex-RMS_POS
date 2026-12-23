<?php

namespace App\Modules\Menu;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** M10c §c7: one weekday time window in which an item can be ordered (branch_id null = every branch). */
class MenuSchedule extends Model
{
    use HasUuids;

    protected $connection = 'tenant';

    protected $table = 'menu_availability_schedules';

    protected $fillable = ['menu_item_id', 'branch_id', 'day_of_week', 'start_time', 'end_time'];

    protected $casts = ['day_of_week' => 'integer'];

    public function present(): array
    {
        return ['id' => $this->id, 'branch_id' => $this->branch_id, 'day_of_week' => $this->day_of_week,
            'start_time' => substr((string) $this->start_time, 0, 5), 'end_time' => substr((string) $this->end_time, 0, 5)];
    }
}
