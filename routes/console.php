<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Уведомления CRM: за 24 и 2 часа до показа, запрос итога через час после; пять минут — достаточная точность.
Schedule::command('crm:notifications')->everyFiveMinutes();

// Поиски по сайтам, у которых оборвался опрос (рестарт Horizon, потеря задания): закрываем по таймауту.
Schedule::command('search:sweep')->everyFiveMinutes();

// Снимок цены, комнат и микрорайона объектов аренды в работе — для подбора пар (решение 18.11).
Schedule::command('pins:snapshot --stale=24')->dailyAt('04:30');
// Реестр: объект без снимка исходного объявления (Real Estate не ответил при взятии) дозаполняется (15.12.2026).
Schedule::command('pins:snapshot --register')->hourly()->withoutOverlapping();

// Активность сотрудников: пропавшие сессии закрываются, история старше месяца удаляется (решение 15.12.2026).
Schedule::command('presence:sweep')->everyFiveMinutes()->withoutOverlapping();

// Курс доллара НБГ для пересчёта цен (17.12.2026). НБГ публикует курс на завтра около 17:00;
// раз в час — чтобы пропущенный запуск или сбой НБГ не оставлял старый курс надолго.
Schedule::command('rates:nbg')->hourlyAt(10)->withoutOverlapping();

// Сроки хранения (решение 21.12.2026): работает только после `retention:mode report|ask`, ничего не удаляет.
Schedule::command('retention:run')->everyTenMinutes()->withoutOverlapping();
