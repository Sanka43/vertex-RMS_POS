<?php

namespace App\Modules\Staff;

use App\Core\Tenant\TenantModel;

/** Employee profile, optionally linked 1:1 to a login (docs/m12-spec.md decision 5). NIC is encrypted at rest and masked in the API. */
class Employee extends TenantModel
{
    public const STATUSES = ['active', 'on_leave', 'terminated'];

    protected $fillable = ['business_id', 'user_id', 'employee_code', 'first_name', 'last_name', 'job_title', 'phone', 'nic_encrypted',
        'hourly_rate', 'employment_status', 'pin_hash', 'created_by'];

    protected $hidden = ['pin_hash', 'nic_encrypted'];

    protected $attributes = ['employment_status' => 'active'];

    protected $casts = ['nic_encrypted' => 'encrypted', 'pin_hash' => 'hashed'];

    public function branchIds(): array
    {
        return $this->getConnection()->table('employee_branches')->where('employee_id', $this->id)->pluck('branch_id')->all();
    }

    public function name(): string
    {
        return trim($this->first_name.' '.($this->last_name ?? ''));
    }

    /** "*********123V": only the last 4 characters are shown. */
    public function maskedNic(): ?string
    {
        $n = $this->nic_encrypted;

        return $n === null ? null : str_repeat('*', max(0, mb_strlen($n) - 4)).mb_substr($n, -4);
    }
}
