<?php

use App\Core\Http\EnvList;

// Read by Laravel's TrustProxies middleware. Only these addresses may set X-Forwarded-*.
// Empty = trust nobody, which is right for deploy/: Nginx already passes PHP the real client address.
return [
    'proxies' => EnvList::proxies(env('TRUSTED_PROXIES')),
];
