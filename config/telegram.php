<?php

return [
    // Бот Telegram: один на окружение (локально и на проде — разные). Пустой токен — канал выключен.
    'token' => env('TELEGRAM_BOT_TOKEN'),
    'username' => env('TELEGRAM_BOT_USERNAME'),
    'webhook_secret' => env('TELEGRAM_WEBHOOK_SECRET'),

    // События журнала, которые уходят в общий чат компании (pin.* на старте не шлём).
    'company_events' => [
        'deal.opened',
        'deal.stage_changed',
        'deal.won',
        'deal.lost',
        'viewing.scheduled',
        'viewing.rescheduled',
        'viewing.outcome',
        'lease.expiring',
    ],

    'viewing_length_minutes' => 60,
    'lease_notice_days' => 30,
    'quiet_hours' => ['from' => '22:00', 'to' => '08:00'],
    'link_ttl_minutes' => 15,
    'send_retry_minutes' => 60,
];
