<?php

namespace App\Providers\Filament;

use App\Filament\LocaleMenu;
use App\Filament\Pages\Auth\Login;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\MyPortals;
use App\Filament\Pages\MyTelegram;
use App\Http\Middleware\SetUserLocale;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Blade;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login(Login::class)
            // Таблицы людей и номеров широкие: без этого действия уезжали за прокрутку.
            ->maxContentWidth(Width::Full)
            // Свои классы Tailwind в видах карточки и сетки: без темы их нет в CSS панели.
            ->viteTheme('resources/css/filament/admin/theme.css')
            ->databaseNotifications()
            ->databaseNotificationsPolling('30s')
            ->userMenuItems([
                ...LocaleMenu::items(),
                // Учётки на порталах: страница вне главного меню, пункт видят те, кто публикует.
                'my-portals' => Action::make('my-portals')
                    ->label(fn (): string => __('gshome.portals.my.title'))
                    ->icon(Heroicon::OutlinedKey)
                    ->url(fn (): string => MyPortals::getUrl())
                    ->visible(fn (): bool => MyPortals::canAccess())
                    ->sort(1),
                // Личный Telegram: виден, когда бот настроен.
                'my-telegram' => Action::make('my-telegram')
                    ->label(fn (): string => __('gshome.telegram.my.title'))
                    ->icon(Heroicon::OutlinedPaperAirplane)
                    ->url(fn (): string => MyTelegram::getUrl())
                    ->visible(fn (): bool => MyTelegram::canAccess())
                    ->sort(2),
            ])
            // Кнопка «Найти квартиру» видна на каждом экране панели, всем ролям.
            ->renderHook(PanelsRenderHook::USER_MENU_BEFORE, fn (): string => Auth::user() instanceof User && Auth::user()->isDeveloper() ? Blade::render('@livewire(\App\Livewire\FindListing::class)') : '')
            // Рядом — «По ссылке»: ссылка myhome / ss.ge на объявление или выдачу (видна, когда Real Estate принимает ссылки).
            ->renderHook(PanelsRenderHook::USER_MENU_BEFORE, fn (): string => Auth::check() ? Blade::render('@livewire(\App\Livewire\ImportByLink::class)') : '')
            ->brandName('JS Home')
            ->brandLogo(asset('images/brand/logo-navy.png'))
            ->darkModeBrandLogo(asset('images/brand/logo-white.png'))
            ->brandLogoHeight('3.25rem')
            ->favicon(asset('images/brand/icon-32.png'))
            ->renderHook(PanelsRenderHook::BODY_END, fn (): string => Auth::check() ? Blade::render('@livewire(\App\Livewire\NotificationToasts::class)') : '')
            // Активность сотрудников: сигнал страницы раз в минуту (решение 15.12.2026).
            ->renderHook(PanelsRenderHook::BODY_END, fn (): string => Auth::check() ? view('filament.presence')->render() : '')
            ->renderHook(PanelsRenderHook::AUTH_LOGIN_FORM_AFTER, fn (): string => view('filament.presence-notice')->render())
            ->renderHook(PanelsRenderHook::TOPBAR_LOGO_AFTER, fn (): string => Auth::check() ? view('filament.brand.back')->render() : '')
            ->renderHook(PanelsRenderHook::HEAD_END, fn () => view('filament.brand.head'))
            // Окно выбора места как на MyHome: хранилище до старта Alpine, окно — одно на панель (17.12.2026).
            ->renderHook(PanelsRenderHook::HEAD_END, fn (): string => Auth::check() ? view('filament.place-picker-store')->render() : '')
            ->renderHook(PanelsRenderHook::BODY_END, fn (): string => Auth::check() ? view('filament.place-picker')->render() : '')
            ->renderHook(PanelsRenderHook::FOOTER, fn () => view('filament.brand.contacts'))
            ->renderHook(PanelsRenderHook::AUTH_LOGIN_FORM_AFTER, fn () => view('filament.brand.contacts'))
            // Тёмно-синий агентства; палитра Filament строится по светлоте, 400-600 читаются и в тёмной теме.
            ->colors([
                'primary' => Color::generateV3Palette('#0c1a4a'),
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
            ])
            // Livewire-запросы (фильтр, кнопка, догрузка) идут мимо маршрута панели и выполняют
            // только постоянные middleware: без isPersistent язык после первого клика — APP_LOCALE.
            ->middleware([SetUserLocale::class], isPersistent: true)
            ->middleware([
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
