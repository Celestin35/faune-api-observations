<?php

return [
    'driver' => 'database',
    'lifetime' => (int) env('SESSION_LIFETIME', 120),
    'encrypt' => true,
    'cookie' => 'biodiversite_session',
    'secure' => env('APP_ENV') === 'production' || (bool) env('SESSION_SECURE_COOKIE', false),
    'http_only' => true,
    'same_site' => 'lax',
    'expire_on_close' => true,
];
