<?php

use App\Http\Controllers\ArchiveToggleController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\PlacesController;
use App\Http\Controllers\PresenceController;
use App\Http\Controllers\PriceCurrencyController;
use App\Http\Controllers\TelegramWebhookController;
use App\Http\Middleware\SetUserLocale;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

Route::redirect('/', '/admin');

Route::post('/locale/{locale}', LocaleController::class)
    ->middleware('auth')
    ->name('locale.switch');

Route::post('/archive-toggle', ArchiveToggleController::class)
    ->middleware('auth')
    ->name('archive.toggle');

// Валюта цен сотрудника: доллары или лари (решение 17.12.2026).
Route::post('/price-currency', PriceCurrencyController::class)
    ->middleware('auth')
    ->name('price.currency');

// Окно выбора места: города, районы с микрорайонами (решение 17.12.2026).
// Язык сотрудника: названия городов и районов на его языке, а не на языке по умолчанию.
Route::middleware(['auth', SetUserLocale::class])->group(function () {
    Route::get('/places/cities', [PlacesController::class, 'cities'])->name('places.cities');
    Route::get('/places/{city}', [PlacesController::class, 'districts'])->whereNumber('city')->name('places.districts');
});

// Активность сотрудников: сигнал открытой страницы панели (решение 15.12.2026).
Route::post('/presence', PresenceController::class)
    ->middleware(['auth', 'throttle:20,1'])
    ->name('presence.beat');

// Без сессии, cookie и CSRF: защита — секрет в заголовке, а запись в `sessions` на каждый запрос не нужна.
Route::post('/telegram/webhook', TelegramWebhookController::class)
    ->withoutMiddleware([
        EncryptCookies::class, AddQueuedCookiesToResponse::class, StartSession::class,
        ShareErrorsFromSession::class, PreventRequestForgery::class,
    ])
    ->name('telegram.webhook');
