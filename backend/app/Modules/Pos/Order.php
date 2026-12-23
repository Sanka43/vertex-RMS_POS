<?php

namespace App\Modules\Pos;

use App\Core\Tenant\TenantModel;
use App\Modules\Customers\Customer;
use App\Modules\Tables\DiningTable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Order extends TenantModel
{
    public const STATUSES = ['open', 'billed', 'paid', 'partially_refunded', 'refunded', 'cancelled'];

    public const TYPES = ['dine_in', 'takeaway', 'pickup', 'delivery'];

    protected $guarded = ['id'];

    protected $casts = [
        'business_date' => 'date:Y-m-d', 'guest_count' => 'integer', 'version' => 'integer',
        'subtotal' => 'decimal:2', 'discount_total' => 'decimal:2', 'service_charge_total' => 'decimal:2', 'tax_total' => 'decimal:2',
        'grand_total' => 'decimal:2', 'paid_total' => 'decimal:2', 'refunded_total' => 'decimal:2', 'discount_value' => 'decimal:2', 'delivery_fee' => 'decimal:2', 'pickup_at' => 'datetime',
        'opened_at' => 'datetime', 'closed_at' => 'datetime', 'cancelled_at' => 'datetime', 'held_at' => 'datetime',
    ];

    public function lines(): HasMany
    {
        return $this->hasMany(OrderLine::class)->orderBy('created_at')->orderBy('id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function table(): BelongsTo
    {
        return $this->belongsTo(DiningTable::class, 'table_id');
    }

    public function bills(): HasMany
    {
        return $this->hasMany(Bill::class);
    }

    public function liveBill(): ?Bill
    {
        return $this->bills()->where('status', '!=', 'void')->first();
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class)->orderBy('received_at')->orderBy('id');
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class)->orderBy('refunded_at')->orderBy('id');
    }
}
