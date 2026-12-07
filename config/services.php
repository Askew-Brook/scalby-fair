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

    'turnstile' => [
        'site_key' => env('TURNSTILE_SITE_KEY'),
        'secret_key' => env('TURNSTILE_SECRET_KEY'),
        'hostname' => env('TURNSTILE_HOSTNAME', parse_url(env('APP_URL', 'http://localhost'), PHP_URL_HOST)),
    ],

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'stripe' => [
        'secret' => env('STRIPE_SECRET_KEY'),
        'api_version' => env('STRIPE_API_VERSION', '2022-11-15'),
        'stall_webhook_secret' => env('STRIPE_STALL_WEBHOOK_SECRET', env('STRIPE_WEBHOOK_SECRET')),
        'walk_webhook_secret' => env('STRIPE_WALK_WEBHOOK_SECRET', env('STRIPE_WEBHOOK_SECRET')),
        'donation_webhook_secret' => env('STRIPE_DONATION_WEBHOOK_SECRET', env('STRIPE_WEBHOOK_SECRET')),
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

];
