<?php

namespace App\Modules\Pos;

use App\Core\Tenant\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Bill extends TenantModel
{
    protected $guarded = ['id'];

    protected $casts = [
        'subtotal' => 'decimal:2', 'discount_total' => 'decimal:2', 'service_charge_total' => 'decimal:2', 'tax_total' => 'decimal:2',
        'tax_inclusive_total' => 'decimal:2', 'grand_total' => 'decimal:2', 'paid_total' => 'decimal:2', 'balance_due' => 'decimal:2', 'delivery_fee' => 'decimal:2', 'promotion_total' => 'decimal:2',
        'print_count' => 'integer', 'issued_at' => 'datetime', 'voided_at' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(BillLine::class)->orderBy('created_at')->orderBy('id');
    }

    public function taxes(): HasMany
    {
        return $this->hasMany(BillTax::class)->orderByRaw("tax_type = 'tax'")->orderBy('tax_name');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class)->orderBy('received_at')->orderBy('id');
    }
}
