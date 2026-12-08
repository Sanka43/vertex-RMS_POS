<?php

namespace App\Modules\Pos;

use App\Core\Tenant\TenantModel;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OrderLine extends TenantModel
{
    protected $guarded = ['id'];

    protected $casts = [
        'quantity' => 'decimal:3', 'unit_price' => 'decimal:2', 'modifiers_total' => 'decimal:2', 'line_subtotal' => 'decimal:2',
        'line_discount_value' => 'decimal:2', 'line_discount_amount' => 'decimal:2', 'tax_profile_ids' => 'array', 'voided_at' => 'datetime',
    ];

    public function modifiers(): HasMany
    {
        return $this->hasMany(OrderLineModifier::class)->orderBy('created_at')->orderBy('id');
    }
}
