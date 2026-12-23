<?php

namespace App\Modules\Pos;

use App\Core\Tenant\TenantModel;

/** M10d §d4.3: a chosen combo component. Append-only (D23); M11 deducts stock from these rows. */
class OrderLineComponent extends TenantModel
{
    public const UPDATED_AT = null;

    protected $table = 'order_line_components';

    protected $guarded = ['id'];

    protected $casts = ['price_delta' => 'decimal:2', 'quantity' => 'decimal:3'];
}
