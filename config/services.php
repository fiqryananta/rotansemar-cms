<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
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

    'semar_betul' => [
        'base_url' => env('SEMAR_BETUL_BASE_URL', 'https://app.dinkes.semarangkota.go.id/tb/api'),
        'username' => env('SEMAR_BETUL_USERNAME'),
        'password' => env('SEMAR_BETUL_PASSWORD'),
        'timeout' => (int) env('SEMAR_BETUL_TIMEOUT', 30),
        'connect_timeout' => (int) env('SEMAR_BETUL_CONNECT_TIMEOUT', 5),
        'concurrency' => (int) env('SEMAR_BETUL_CONCURRENCY', 6),
        'cache_ttl' => (int) env('SEMAR_BETUL_CACHE_TTL', 600),
        'max_pages' => (int) env('SEMAR_BETUL_MAX_PAGES', 50),
    ],

];
