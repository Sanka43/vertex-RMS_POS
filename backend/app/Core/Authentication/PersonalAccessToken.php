<?php

namespace App\Core\Authentication;

use Laravel\Sanctum\PersonalAccessToken as SanctumToken;

/** Tokens live in the tenant database, so one tenant's token means nothing to another. */
class PersonalAccessToken extends SanctumToken
{
    protected $connection = 'tenant';

    protected $table = 'personal_access_tokens';
}
