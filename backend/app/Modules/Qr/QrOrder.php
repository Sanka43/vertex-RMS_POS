<?php

namespace App\Modules\Qr;

use App\Core\Tenant\TenantModel;
use App\Modules\Pos\OrderLine;
use App\Modules\Tables\DiningTable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One customer submit. Unique (qr_session_id, submit_id) makes a double tap one set of lines (Aegis M2). */
class QrOrder extends TenantModel
{
    protected $guarded = ['id'];

    protected $casts = ['response' => 'array', 'total' => 'decimal:2', 'line_count' => 'integer'];

    public function lines(): HasMany
    {
        return $this->hasMany(OrderLine::class)->withTrashed()->orderBy('created_at')->orderBy('id');
    }

    public function table(): BelongsTo
    {
        return $this->belongsTo(DiningTable::class, 'table_id');
    }
}
