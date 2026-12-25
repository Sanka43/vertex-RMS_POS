<?php

namespace App\Modules\Customers;

use App\Core\Tenant\TenantModel;
use App\Modules\Pos\Order;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Customer book entry, per business (docs/m8-spec.md). Never deleted: anonymise clears the personal fields. */
class Customer extends TenantModel
{
    protected $fillable = ['business_id', 'customer_code', 'first_name', 'last_name', 'phone', 'email', 'date_of_birth', 'notes',
        'marketing_consent', 'consent_updated_at', 'status', 'created_by', 'anonymised_at', 'opt_in_at', 'opt_out_at', 'consent_source'];

    protected $attributes = ['status' => 'active', 'marketing_consent' => false];

    protected $casts = ['date_of_birth' => 'date', 'marketing_consent' => 'boolean', 'consent_updated_at' => 'datetime', 'anonymised_at' => 'datetime',
        'opt_in_at' => 'datetime', 'opt_out_at' => 'datetime', 'points_balance' => 'integer'];

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function isAnonymised(): bool
    {
        return $this->status === 'anonymised';
    }

    public function delete(): ?bool
    {
        throw new \LogicException('Customers are never deleted; anonymise instead.');
    }
}
