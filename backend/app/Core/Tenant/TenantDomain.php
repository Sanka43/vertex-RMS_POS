<?php

namespace App\Core\Tenant;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class TenantDomain extends Model
{
    use HasUuids;

    protected $connection = 'control';

    protected $fillable = ['tenant_id', 'domain', 'is_primary', 'verified_at'];

    protected $casts = ['is_primary' => 'boolean', 'verified_at' => 'datetime'];
}
