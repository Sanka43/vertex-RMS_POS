<?php

namespace App\Core\Tenant;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class ProvisioningJob extends Model
{
    use HasUuids;

    protected $connection = 'control';

    protected $table = 'tenant_provisioning_jobs';

    protected $fillable = ['tenant_id', 'plan_code', 'status', 'step', 'completed_steps', 'error_message', 'completed_at'];

    protected $attributes = ['status' => 'pending', 'completed_steps' => '[]'];

    protected $casts = ['completed_steps' => 'array', 'completed_at' => 'datetime'];
}
