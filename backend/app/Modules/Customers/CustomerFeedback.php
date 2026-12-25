<?php

namespace App\Modules\Customers;

use App\Core\Tenant\TenantModel;

/** Feedback & service recovery (docs/m12-spec.md decision 3). */
class CustomerFeedback extends TenantModel
{
    protected $table = 'customer_feedback';

    public const CHANNELS = ['pos', 'qr', 'phone', 'online', 'other'];

    protected $fillable = ['business_id', 'branch_id', 'customer_id', 'order_id', 'rating', 'channel', 'comment', 'status',
        'recovery_action', 'goodwill_points', 'voucher_code', 'resolved_by', 'resolved_at', 'created_by'];

    protected $attributes = ['status' => 'open', 'goodwill_points' => 0];

    protected $casts = ['rating' => 'integer', 'goodwill_points' => 'integer', 'resolved_at' => 'datetime'];
}
