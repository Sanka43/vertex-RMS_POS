<?php

namespace App\Modules\Online;

use App\Core\Tenant\TenantModel;

/** Append-only history of an online order (decision 5); the tenant role cannot UPDATE or DELETE it. */
class OnlineOrderEvent extends TenantModel
{
    public const UPDATED_AT = null;

    protected $fillable = ['branch_id', 'online_order_id', 'type', 'from_status', 'to_status', 'reason', 'rider_employee_id', 'user_id'];
}
