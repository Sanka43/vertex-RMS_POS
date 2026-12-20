<?php

namespace App\Core\Tenant;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

/**
 * @property string $id
 * @property string $tenant_code
 * @property string $name
 * @property string $slug
 * @property TenantStatus $status
 */
class Tenant extends Model
{
    use HasUuids;

    protected $connection = 'control';

    protected $fillable = ['tenant_code', 'name', 'slug', 'status', 'deployment_type'];

    protected $casts = ['status' => TenantStatus::class];

    public function database(): HasOne
    {
        return $this->hasOne(TenantDatabase::class);
    }

    public function provisioning(): HasOne
    {
        return $this->hasOne(ProvisioningJob::class);
    }

    public function domains(): HasMany
    {
        return $this->hasMany(TenantDomain::class);
    }

    /** The only way a tenant's status changes: checked transition plus history row. */
    public function transitionTo(TenantStatus $new, ?string $reason = null, ?string $changedBy = null): void
    {
        $this->getConnection()->transaction(function () use ($new, $reason, $changedBy) {
            $current = static::query()->lockForUpdate()->findOrFail($this->id)->status;

            if (! $current->canBecome($new)) {
                throw new InvalidTenantTransition("Tenant cannot change from {$current->value} to {$new->value}.");
            }

            $this->forceFill(['status' => $new])->save();
            $this->getConnection()->table('tenant_status_history')->insert([
                'id' => (string) Str::uuid7(),
                'tenant_id' => $this->id,
                'old_status' => $current->value,
                'new_status' => $new->value,
                'reason' => $reason,
                'changed_by' => $changedBy,
            ]);
        });
    }
}
