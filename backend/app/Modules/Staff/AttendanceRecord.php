<?php

namespace App\Modules\Staff;

use App\Core\Tenant\TenantModel;

/** Clock in/out (docs/m12-spec.md decision 7). One open record per employee; manager edits carry a reason. */
class AttendanceRecord extends TenantModel
{
    public const STALE_HOURS = 16;

    protected $fillable = ['business_id', 'branch_id', 'employee_id', 'clock_in_at', 'clock_out_at', 'source', 'recorded_by', 'edited_by', 'edit_reason'];

    protected $casts = ['clock_in_at' => 'datetime', 'clock_out_at' => 'datetime'];
}
