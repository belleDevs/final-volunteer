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

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'google' => [
        'gmail_client_id' => env('GMAIL_OAUTH_CLIENT_ID'),
        'gmail_client_secret' => env('GMAIL_OAUTH_CLIENT_SECRET'),
        'gmail_refresh_token' => env('GMAIL_OAUTH_REFRESH_TOKEN'),
    ],

    'sms' => [
        'provider' => env('SMS_PROVIDER', 'none'),
        'iprog' => [
            'api_token' => env('IPROG_SMS_API_TOKEN'),
            'timeout' => env('IPROG_SMS_TIMEOUT', 15),
        ],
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
