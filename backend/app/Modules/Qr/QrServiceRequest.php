<?php

namespace App\Modules\Qr;

use App\Core\Tenant\TenantModel;
use App\Modules\Tables\DiningTable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** "Call waiter" / "Ask for bill" from a table (docs/m10b-security.md §5, m10b-ui §3.1). */
class QrServiceRequest extends TenantModel
{
    protected $guarded = ['id'];

    protected $casts = ['handled_at' => 'datetime'];

    public function table(): BelongsTo
    {
        return $this->belongsTo(DiningTable::class, 'table_id');
    }
}
