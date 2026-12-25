<?php

namespace App\Modules\Customers;

use App\Core\Tenant\TenantModel;

/** Append-only points ledger (earn|redeem|adjust|expire|reverse); customers.points_balance is its projection. */
class LoyaltyTransaction extends TenantModel
{
    public const UPDATED_AT = null;

    protected $fillable = ['business_id', 'customer_id', 'order_id', 'feedback_id', 'type', 'points', 'balance_after', 'reason', 'created_by'];

    protected $casts = ['points' => 'integer', 'balance_after' => 'integer'];
}
