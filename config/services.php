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

    // Google Sheets: строка в таблицу компании после публикации на портал. Ключ сервисного аккаунта — файл вне
    // репозитория; без файла или без id таблицы у компании запись выключена.
    'google_sheets' => [
        // 15.12.2026 выключено: вместо таблицы Google — «Реестр» в GS Home с выгрузкой в Excel.
        'enabled' => (bool) env('GOOGLE_SHEETS_ENABLED', false),
        'credentials' => env('GOOGLE_SHEETS_CREDENTIALS'),
        // Бюджет: 4 запроса × таймаут + 10 с замка компании + 5 с замка публикации < timeout задания (55).
        'timeout' => (int) env('GOOGLE_SHEETS_TIMEOUT', 8),
    ],

    // API Real Estate (real-estate.devstudio.ge): источник объявлений, с которыми работают сотрудники.
    // Официальный курс лари Национального банка Грузии: открытый API без ключа (17.12.2026).
    'nbg' => [
        'url' => env('NBG_RATES_URL', 'https://nbg.gov.ge/gw/api/ct/monetarypolicy/currencies/en/json/'),
    ],

    'real_estate' => [
        'url' => env('REAL_ESTATE_API_URL'),
        'key' => env('REAL_ESTATE_API_KEY'),
        // Фильтры phones / exclude_phones есть в API с ветки Real Estate feature/listings-api;
        // на проде включать после её выкладки (неизвестный параметр API отвергает 422).
        'phone_filters' => (bool) env('REAL_ESTATE_PHONE_FILTERS', false),
    ],

    // Порталы (MyHome, ss.ge): логин и пароль у каждого агента свои — таблица portal_accounts (страница «Мои порталы»), не .env.
    // Публикация выключена, пока PORTALS_ENABLED не true. Запросы — с браузерным User-Agent (см. клиенты порталов).
    'myhome' => [
        'enabled' => (bool) env('PORTALS_ENABLED', false),
        'timeout' => 30,
    ],

    'ssge' => [
        'enabled' => (bool) env('PORTALS_ENABLED', false),
        'timeout' => 30,
    ],

];
