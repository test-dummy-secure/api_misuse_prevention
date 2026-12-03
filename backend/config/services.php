<?php

return [
    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'worker' => [
        'token' => env('INTERNAL_WORKER_TOKEN'),
        'url' => env('WORKER_URL', 'http://security-worker:8100'),
    ],

    'apisix' => [
        'timeout' => (int) env('APISIX_HTTP_TIMEOUT', 10),
        'connect_timeout' => (int) env('APISIX_CONNECT_TIMEOUT', 5),
        'page_size' => (int) env('APISIX_PAGE_SIZE', 100),
    ],
];
