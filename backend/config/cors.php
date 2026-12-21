<?php

use App\Core\Http\EnvList;

// The app and the API share one origin, so production lists only that origin (docs/m9-spec.md area 2).
// Unset: the Vite dev server when APP_ENV is local, otherwise no other origin at all.
return [
    'paths' => ['api/*'],
    'allowed_methods' => ['*'],
    'allowed_origins' => EnvList::of(env('CORS_ALLOWED_ORIGINS',
        env('APP_ENV') === 'local' ? 'http://localhost:5173,http://127.0.0.1:5173' : '')),
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['*'],
    'exposed_headers' => [],
    'max_age' => 0,
    'supports_credentials' => false, // bearer tokens, no cookies
];
