<?php

namespace App\Modules\Customers;

use App\Core\Tenant\TenantModel;

/** Preferences and notes: note|allergy|favourite|seating|tag (docs/m12-spec.md §a). Removed by anonymise. */
class CustomerNote extends TenantModel
{
    public const KINDS = ['note', 'allergy', 'favourite', 'seating', 'tag'];

    protected $fillable = ['business_id', 'customer_id', 'kind', 'body', 'created_by'];
}
