<?php

namespace App\Modules\Pos;

use App\Core\Tenant\TenantModel;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One part (child bill) of a split bill (M10c §c2). */
class BillSplit extends TenantModel
{
    public const MONEY = ['subtotal', 'discount_total', 'service_charge_total', 'tax_total', 'delivery_fee', 'grand_total', 'paid_total', 'balance_due'];

    protected $guarded = ['id'];

    protected $casts = [
        'part_no' => 'integer', 'seat_no' => 'integer',
        'subtotal' => 'decimal:2', 'discount_total' => 'decimal:2', 'service_charge_total' => 'decimal:2', 'tax_total' => 'decimal:2',
        'delivery_fee' => 'decimal:2', 'grand_total' => 'decimal:2', 'paid_total' => 'decimal:2', 'balance_due' => 'decimal:2',
    ];

    public function lines(): HasMany
    {
        return $this->hasMany(BillSplitLine::class)->orderBy('created_at')->orderBy('id');
    }
}
