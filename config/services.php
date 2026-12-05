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
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'discord' => [
        'webhook_url' => env('LOG_DISCORD_WEBHOOK_URL'),
        'allow_non_prod' => env('LOG_DISCORD_ALLOW_NON_PROD', false),
        'channels' => [
            'default' => env('DISCORD_NOTIFICATION_WEBHOOK_URL'),
            'merchant_registration' => env('DISCORD_MERCHANT_REGISTRATION_WEBHOOK_URL', env('DISCORD_NOTIFICATION_WEBHOOK_URL')),
            'payment_validation' => env('DISCORD_PAYMENT_VALIDATION_WEBHOOK_URL', env('DISCORD_NOTIFICATION_WEBHOOK_URL')),
            'server_alerts' => env('DISCORD_SERVER_ALERTS_WEBHOOK_URL', env('DISCORD_NOTIFICATION_WEBHOOK_URL')),
        ],
    ],

];
