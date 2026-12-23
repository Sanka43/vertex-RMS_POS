<?php

namespace App\Modules\Pos;

use App\Core\Tenant\TenantModel;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class OrderLine extends TenantModel
{
    use SoftDeletes; // M10b: rejected / timed-out QR lines

    protected $guarded = ['id'];

    protected $casts = [
        'quantity' => 'decimal:3', 'unit_price' => 'decimal:2', 'modifiers_total' => 'decimal:2', 'line_subtotal' => 'decimal:2',
        'line_discount_value' => 'decimal:2', 'line_discount_amount' => 'decimal:2', 'promotion_discount' => 'decimal:2', 'tax_profile_ids' => 'array', 'voided_at' => 'datetime',
        'approved_at' => 'datetime', 'expired_at' => 'datetime',
    ];

    public function modifiers(): HasMany
    {
        return $this->hasMany(OrderLineModifier::class)->orderBy('created_at')->orderBy('id');
    }

    /** M10d §d4.3: chosen combo components (empty for plain items). */
    public function components(): HasMany
    {
        return $this->hasMany(OrderLineComponent::class)->orderBy('created_at')->orderBy('id');
    }
}
