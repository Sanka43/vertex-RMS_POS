<?php

namespace App\Modules\Promotions;

use App\Core\Tenant\TenantModel;

class PromotionTarget extends TenantModel
{
    public $timestamps = false;

    protected $guarded = ['id'];
}
