<?php

namespace App\Modules\Business;

use App\Core\Tenant\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Branch extends TenantModel
{
    protected $fillable = ['business_id', 'branch_code', 'name', 'address', 'phone', 'email', 'timezone', 'currency', 'status', 'cash_variance_threshold', 'qr_requires_approval', 'qr_max_order_value', 'count_approval_threshold', 'po_approval_threshold', 'reservation_default_minutes'];

    /** M12c: shown only through BranchController::withFinance (finance.close holders); never in a raw serialisation. */
    protected $hidden = ['expense_approval_threshold'];

    protected $casts = ['cash_variance_threshold' => 'decimal:2', 'qr_requires_approval' => 'boolean', 'qr_max_order_value' => 'decimal:2', 'count_approval_threshold' => 'decimal:2', 'po_approval_threshold' => 'decimal:2', 'expense_approval_threshold' => 'decimal:2', 'reservation_default_minutes' => 'integer'];

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function taxProfiles(): HasMany
    {
        return $this->hasMany(TaxProfile::class);
    }
}
