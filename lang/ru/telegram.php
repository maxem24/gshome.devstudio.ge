<?php

return [
    'chat' => [
        'test' => 'Тестовое сообщение GS Home: Telegram подключён.',
    ],
    'link' => [
        'hint' => 'Чтобы привязать Telegram, получите ссылку в системе (меню аккаунта) и перейдите по ней.',
        'user_linked' => 'Telegram привязан. Уведомления GS Home будут приходить сюда. Отключить: /stop',
        'company_linked' => 'Чат привязан к компании «:company». Сюда будут приходить уведомления по её сделкам и показам.',
        'expired' => 'Ссылка устарела или уже использована. Получите новую в системе.',
        'wrong_chat_type' => 'Эта ссылка предназначена для другого типа чата. Получите нужную в системе.',
        'not_allowed' => 'Привязать общий чат может только привязанный в Telegram сотрудник с правом вести чат компании.',
        'stopped' => 'Telegram отвязан. Привязать заново можно в системе.',
        'stop_none' => 'Этот чат не привязан ни к одному аккаунту.',
        'unknown_button' => 'Кнопка больше не действует.',
    ],
    'personal' => [
        'scheduled' => 'Назначен показ: :listing, :date в :time.',
        'rescheduled' => 'Показ перенесён: :listing, было :from, теперь :date в :time.',
        'reminder_24h' => 'Напоминание: через 24 часа показ, :listing, :date в :time.',
        'reminder_2h' => 'Скоро показ: :listing, сегодня в :time.',
        'outcome_request' => 'Показ :listing, :date в :time, закончился. Как прошёл?',
        'open_deal' => 'Открыть сделку',
        'lease_expiring' => 'Через :days дн. (:date) заканчивается договор аренды: :listing. Свяжитесь с арендатором и собственником: продление или новый вариант.',
        'open_tasks' => 'Открыть задачи',
    ],
    'outcome' => [
        'saved' => 'Итог записан: :outcome',
        'already' => 'Итог уже внесён: :outcome',
        'edited' => 'Показ :listing. Итог: :outcome',
        'assign' => 'Назначить',
        'forbidden' => 'Нет прав вносить итог по этому показу.',
        'deal_closed' => 'Сделка закрыта, итог не нужен.',
        'not_linked' => 'Аккаунт не привязан к Telegram или недоступен.',
    ],
    'company' => [
        'team' => 'команда :lead',
        'viewing' => 'показ',
        'viewing_moved' => 'показ перенесён, было :from',
        'opened' => ':agent открыл(а) сделку по объекту :listing',
        'stage_changed' => ':agent: сделка по объекту :listing, этап «:stage»',
        'won' => 'Сделка по объекту :listing состоялась: :sum',
        'lost' => ':agent: сделка по объекту :listing закрыта без результата',
        'lease_expiring' => 'Через :days дн. (:date) заканчивается аренда: :listing',
        'outcome' => ':agent: показ :listing, :outcome',
    ],
    'unknown' => 'Кнопка больше не действует.',
];
