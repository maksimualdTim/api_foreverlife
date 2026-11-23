<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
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
    'telegram' => [
        'bot_token' => env('TELEGRAM_BOT_TOKEN'),
        'bot_username' => env('TELEGRAM_BOT_USERNAME'),
        'webhook_secret' => env('TELEGRAM_WEBHOOK_SECRET'),
        'transfers_chat_id' => env('TELEGRAM_TRANSFERS_CHAT_ID'),
        /** HTTPS entry of the cabinet as a Mini App (the Next.js /tg route). */
        'mini_app_url' => env('TELEGRAM_MINI_APP_URL'),
        /** How old Mini App initData may be when it signs someone in, in seconds. */
        'init_data_ttl' => (int) env('TELEGRAM_INIT_DATA_TTL', 86400),
        /**
         * Telegram Login (OpenID Connect). Client ID and secret come from
         *
         * @BotFather → bot → Login Widget; the redirect URI (the Next.js
         * /login/telegram page) must be listed there under Allowed URLs.
         */
        'login' => [
            'client_id' => env('TELEGRAM_LOGIN_CLIENT_ID'),
            'client_secret' => env('TELEGRAM_LOGIN_CLIENT_SECRET'),
            'redirect_uri' => env('TELEGRAM_LOGIN_REDIRECT_URI'),
        ],
    ],
    'payme' => [
        'login' => env('PAYME_LOGIN', 'Paycom'),
        'merchant_id' => env('PAYME_MERCHANT_ID'),
        'key' => env('PAYME_MERCHANT_KEY'),
        'checkout_url' => env('PAYME_CHECKOUT_URL', 'https://checkout.paycom.uz'),
        'fee_percent' => env('PAYME_FEE_PERCENT', '1.5'),
    ],
    'central_bank' => [
        'rates_url' => env('CBU_RATES_URL', 'https://cbu.uz/ru/arkhiv-kursov-valyut/json/'),
    ],
];
