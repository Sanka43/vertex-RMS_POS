<?php

namespace App\Core\Platform;

use Illuminate\Database\Eloquent\Model;

/**
 * What a correct password gives an operator: the right to enrol or enter a code, nothing else (docs/m9-2fa.md).
 *
 * @property string $user_id
 * @property 'verify'|'enroll' $next
 * @property ?string $secret_encrypted decrypted when read
 * @property int $failures
 */
class LoginChallenge extends Model
{
    public const UPDATED_AT = null;

    protected $connection = 'control';

    protected $table = 'platform_login_challenges';

    protected $fillable = ['user_id', 'token_hash', 'next', 'expires_at'];

    protected $hidden = ['token_hash', 'secret_encrypted'];

    protected $casts = ['expires_at' => 'datetime', 'secret_encrypted' => 'encrypted', 'failures' => 'integer'];
}
