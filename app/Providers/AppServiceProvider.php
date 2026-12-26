<?php

namespace App\Providers;

use App\Filament\Pages\Listings;
use App\Models\PortalAccount;
use App\Models\User;
use App\Portals\SsGe\CollectorSsGeGateway;
use App\Portals\SsGe\SsGeGateway;
use App\Presence\Presence;
use App\RealEstate\Collector\CollectorApi;
use App\Support\BugsnagRedactor;
use Filament\Tables\Table;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use LogicException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Запросы к ss.ge — через сборщика агента (PortalClients передаёт учётку и префикс request_key).
        $this->app->bind(SsGeGateway::class, function ($app, array $params): SsGeGateway {
            if (! ($params['account'] ?? null) instanceof PortalAccount || ! is_string($params['keyPrefix'] ?? null)) {
                throw new LogicException('SsGeGateway собирается только через PortalClients::for (нужны account и keyPrefix).');
            }

            return new CollectorSsGeGateway($app->make(CollectorApi::class), $params['account'], $params['keyPrefix']);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // redacted_keys сверяет только имена ключей; значения внутри текста SQL и Livewire-снимков чистит колбэк.
        $this->callAfterResolving('bugsnag', fn ($client) => $client->registerCallback(new BugsnagRedactor));

        // Иначе Filament подставляет в пустую таблицу имя модели: «არაა listing pin».
        Table::configureUsing(fn (Table $table): Table => $table->emptyStateHeading(fn (): string => __('gshome.table_empty')));

        // regenerate(true) при входе уничтожает старый id, но оставляет данные в памяти запроса.
        Event::listen(Login::class, fn () => Listings::forgetRememberedFilters());

        // Активность сотрудников (решение 15.12.2026): вход открывает сессию, выход закрывает.
        Event::listen(Login::class, function (Login $event): void {
            if ($event->user instanceof User) {
                app(Presence::class)->login($event->user);
            }
        });
        Event::listen(Logout::class, function (Logout $event): void {
            if ($event->user instanceof User) {
                app(Presence::class)->logout($event->user);
            }
        });
    }
}
