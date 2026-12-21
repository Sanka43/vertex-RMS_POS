<?php

namespace App\Core\Backup;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * `checks` holds database names (needed for undo), so it must never be returned by the API.
 *
 * @property string $id
 * @property string|null $tenant_id
 * @property string $status
 * @property array $checks
 * @property Carbon $started_at
 * @property Carbon|null $finished_at
 */
class RestoreRecord extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $connection = 'control';

    protected $table = 'platform_restore_records';

    protected $guarded = [];

    protected $attributes = ['status' => 'running', 'checks' => '{}'];

    protected $casts = ['checks' => 'array', 'started_at' => 'datetime', 'finished_at' => 'datetime'];
}
