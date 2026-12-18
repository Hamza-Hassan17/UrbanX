<?php

return [
    'enabled' => (bool) env('MEEZAN_ENABLED', false),
    'base_url' => rtrim((string) env('MEEZAN_BASE_URL', 'https://test-securepayment.meezanbank.com:9716/payment/rest'), '/'),
    'proxy_url' => env('MEEZAN_PROXY_URL') ? rtrim((string) env('MEEZAN_PROXY_URL'), '/') : null,
    'proxy_secret' => env('MEEZAN_PROXY_SECRET'),
    'username' => env('MEEZAN_USERNAME'),
    'password' => env('MEEZAN_PASSWORD'),
    'currency' => (string) env('MEEZAN_CURRENCY', '586'),
    'return_url' => env('MEEZAN_RETURN_URL', rtrim((string) env('APP_URL', 'http://localhost'), '/') . '/payments/meezan/return'),
    'session_timeout' => (int) env('MEEZAN_SESSION_TIMEOUT', 1200),
    'connect_timeout' => (int) env('MEEZAN_CONNECT_TIMEOUT', 10),
    'timeout' => (int) env('MEEZAN_TIMEOUT', 25),
];
