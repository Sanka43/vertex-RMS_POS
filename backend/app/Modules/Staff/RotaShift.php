<?php

namespace App\Modules\Staff;

use App\Core\Tenant\TenantModel;

/** Planned shift (docs/m12-spec.md decision 6). Overlap per employee is refused (rota_overlap). */
class RotaShift extends TenantModel
{
    protected $fillable = ['business_id', 'branch_id', 'employee_id', 'starts_at', 'ends_at', 'role', 'published', 'created_by'];

    protected $casts = ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'published' => 'boolean'];
}
