<?php

return [
    // Сколько ждать сборщиков, прежде чем сдаться (timed_out).
    'timeout_minutes' => 30,

    // Пауза между опросами Real Estate.
    'poll_seconds' => 10,

    // Свежий готовый поиск с теми же фильтрами отдаём без нового запроса.
    'reuse_minutes' => 30,

    // Поиск по сайтам (кнопка в шапке) — только для разработчиков: обновить базу. Агенты работают с базой.
    'developers' => array_values(array_filter(array_map(
        fn (string $e): string => strtolower(trim($e)),
        explode(',', (string) env('DEVELOPERS', '')),
    ))),
];
