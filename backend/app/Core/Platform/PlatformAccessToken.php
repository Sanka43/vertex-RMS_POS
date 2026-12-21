<?php

namespace App\Core\Platform;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/** Platform operator token in the control DB (docs/m8-spec.md decision 9). Never accepted on tenant routes. */
class PlatformAccessToken extends Model
{
    protected $connection = 'control';

    protected $table = 'platform_access_tokens';

    protected $fillable = ['name', 'token', 'abilities', 'expires_at'];

    protected $hidden = ['token'];

    protected $casts = ['abilities' => 'json', 'last_used_at' => 'datetime', 'expires_at' => 'datetime', 'two_factor_at' => 'datetime'];

    public function tokenable(): MorphTo
    {
        return $this->morphTo('tokenable');
    }
}
