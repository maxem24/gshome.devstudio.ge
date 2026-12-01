<?php

use App\Http\Controllers\ArchiveToggleController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\TelegramWebhookController;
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

// Без сессии, cookie и CSRF: защита — секрет в заголовке, а запись в `sessions` на каждый запрос не нужна.
Route::post('/telegram/webhook', TelegramWebhookController::class)
    ->withoutMiddleware([
        EncryptCookies::class, AddQueuedCookiesToResponse::class, StartSession::class,
        ShareErrorsFromSession::class, PreventRequestForgery::class,
    ])
    ->name('telegram.webhook');
