<?php

namespace App\Modules\Pos;

use App\Core\Tenant\TenantModel;

/** Append-only (D23): inserted once, never updated or deleted. */
class BillLine extends TenantModel
{
    public const UPDATED_AT = null;

    protected $table = 'bill_lines';

    protected $guarded = ['id'];
}
