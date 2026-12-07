<?php

namespace App\Core\Tenant;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Base class for every model stored in a tenant database. */
abstract class TenantModel extends Model
{
    use HasUuids;

    protected $connection = 'tenant';
}
