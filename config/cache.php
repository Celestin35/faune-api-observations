<?php

return [
    'default' => env('CACHE_STORE', 'array'),
    'limiter' => env('ACCOUNT_RATE_LIMIT_STORE', 'account_limits'),
    'stores' => [
        'account_limits' => ['driver' => 'database', 'table' => 'account_rate_limits'],
        'array' => ['driver' => 'array', 'serialize' => false],
        'file' => ['driver' => 'file', 'path' => storage_path('framework/cache/data')],
    ],
    'prefix' => env('CACHE_PREFIX', 'observations_api_audit_cache'),
];
