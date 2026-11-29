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

    // API Real Estate (real-estate.devstudio.ge): источник объявлений, с которыми работают сотрудники.
    'real_estate' => [
        'url' => env('REAL_ESTATE_API_URL'),
        'key' => env('REAL_ESTATE_API_KEY'),
        // Фильтры phones / exclude_phones есть в API с ветки Real Estate feature/listings-api;
        // на проде включать после её выкладки (неизвестный параметр API отвергает 422).
        'phone_filters' => (bool) env('REAL_ESTATE_PHONE_FILTERS', false),
    ],

    // Порталы (MyHome, ss.ge): логин и пароль — только в .env на сервере, не в git.
    // Публикация выключена, пока PORTALS_ENABLED не true. Запросы — с браузерным User-Agent (см. клиенты порталов).
    'myhome' => [
        'username' => env('MYHOME_USERNAME'),
        'password' => env('MYHOME_PASSWORD'),
        'enabled' => (bool) env('PORTALS_ENABLED', false),
        'timeout' => 30,
    ],

    'ssge' => [
        'username' => env('SS_USERNAME'),
        'password' => env('SS_PASSWORD'),
        'enabled' => (bool) env('PORTALS_ENABLED', false),
        'timeout' => 30,
    ],

];
