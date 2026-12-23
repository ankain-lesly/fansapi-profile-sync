<?php

declare(strict_types=1);

return [
    'source' => env('FANSAPI_SOURCE', 'fixture'),

    'upstream' => [
        'base_url' => rtrim((string) env('FANSAPI_UPSTREAM_BASE_URL', 'https://onlyfans.com/api2/v2'), '/'),
        'connect_timeout' => (int) env('FANSAPI_CONNECT_TIMEOUT', 5),
        'timeout' => (int) env('FANSAPI_TIMEOUT', 15),
        'max_body_bytes' => (int) env('FANSAPI_MAX_BODY_BYTES', 262_144),
        'user_agent' => (string) env('FANSAPI_USER_AGENT', 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36'),
        'app_token' => env('FANSAPI_APP_TOKEN'),
        'sign' => env('FANSAPI_SIGN'),
        'time' => env('FANSAPI_TIME'),
        'x_bc' => env('FANSAPI_X_BC'),
    ],

    'queue' => [
        'max_429_retries' => (int) env('FANSAPI_MAX_429_RETRIES', 3),
        'max_transient_retries' => (int) env('FANSAPI_MAX_TRANSIENT_RETRIES', 3),
        'jitter_min_seconds' => (int) env('FANSAPI_JITTER_MIN_SECONDS', 1),
        'jitter_max_seconds' => (int) env('FANSAPI_JITTER_MAX_SECONDS', 3),
        'account_cooldown_seconds' => (int) env('FANSAPI_ACCOUNT_COOLDOWN_SECONDS', 2),
        'account_lock_seconds' => (int) env('FANSAPI_ACCOUNT_LOCK_SECONDS', 35),
    ],
];
