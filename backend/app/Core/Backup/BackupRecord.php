<?php

namespace App\Core\Backup;

use App\Core\Tenant\Tenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string|null $tenant_id
 * @property string $status
 * @property string $copy_status
 * @property string|null $file_name
 * @property int|null $size_bytes
 * @property string|null $sha256
 * @property Carbon $started_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $pruned_at
 */
class BackupRecord extends Model
{
    use HasUuids;

    public const KINDS = ['scheduled', 'pre_upgrade', 'manual'];

    public $timestamps = false;

    protected $connection = 'control';

    protected $table = 'platform_backup_records';

    protected $guarded = [];

    protected $casts = ['size_bytes' => 'integer', 'started_at' => 'datetime', 'finished_at' => 'datetime', 'pruned_at' => 'datetime'];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
