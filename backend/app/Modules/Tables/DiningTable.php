<?php

namespace App\Modules\Tables;

use App\Core\Tenant\TenantModel;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class DiningTable extends TenantModel
{
    public const STATUSES = ['available', 'occupied', 'reserved', 'out_of_service'];

    protected $fillable = ['branch_id', 'floor_id', 'code', 'seats', 'status', 'sort_order', 'assigned_user_id', 'pos_x', 'pos_y', 'width', 'height', 'shape', 'rotation'];

    public const SHAPES = ['rect', 'round'];

    public const ROTATIONS = [0, 90, 180, 270];

    protected $casts = ['seats' => 'integer', 'sort_order' => 'integer', 'pos_x' => 'integer', 'pos_y' => 'integer', 'width' => 'integer', 'height' => 'integer', 'rotation' => 'integer', 'archived_at' => 'datetime'];

    protected $hidden = ['floor'];

    protected $appends = ['floor_name'];

    public function floor(): BelongsTo
    {
        return $this->belongsTo(Floor::class);
    }

    protected function code(): Attribute
    {
        return Attribute::set(fn (string $value) => Str::upper($value));
    }

    protected function floorName(): Attribute
    {
        return Attribute::get(fn () => $this->floor?->name);
    }
}
