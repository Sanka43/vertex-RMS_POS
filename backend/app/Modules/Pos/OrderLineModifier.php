<?php

namespace App\Modules\Pos;

use App\Core\Tenant\TenantModel;

/** Append-only (D23): inserted once, never updated or deleted. */
class OrderLineModifier extends TenantModel
{
    public const UPDATED_AT = null;

    protected $table = 'order_line_modifiers';

    protected $guarded = ['id'];
}
