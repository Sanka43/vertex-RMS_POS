<?php

namespace App\Modules\Qr;

use App\Core\Tenant\TenantModel;
use App\Modules\Tables\DiningTable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A printed table QR code. Only the SHA-256 hash of the secret is stored (docs/m10b-security.md §3). */
class QrToken extends TenantModel
{
    protected $guarded = ['id'];

    protected $hidden = ['token_hash'];

    protected $casts = ['active' => 'boolean', 'deactivated_at' => 'datetime'];

    public function table(): BelongsTo
    {
        return $this->belongsTo(DiningTable::class, 'table_id');
    }
}
