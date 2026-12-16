<?php

namespace App\Filament\Resources\Clients;

use App\Filament\Pages\MyObjects;
use App\Filament\RelationManagers\JournalRelationManager;
use App\Filament\Resources\Clients\Pages\CreateClient;
use App\Filament\Resources\Clients\Pages\EditClient;
use App\Filament\Resources\Clients\Pages\ListClients;
use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Filament\Resources\Clients\RelationManagers\DealsRelationManager;
use App\Filament\Resources\Clients\Schemas\ClientForm;
use App\Filament\Resources\Clients\Tables\ClientsTable;
use App\Models\Client;
use App\Models\User;
use BackedEnum;
use Filament\Navigation\NavigationItem;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

use function Filament\Support\original_request;

class ClientResource extends Resource
{
    protected static ?string $model = Client::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static ?int $navigationSort = 1;

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('gshome.crm.nav_group');
    }

    /** @return list<NavigationItem> */
    public static function getNavigationItems(): array
    {
        // Один пункт «Эксклюзив» на два экрана: клиенты с фильтром и «Мои объекты» с ?exclusive=1;
        // между ними — вкладки (partials/exclusive-tabs). Открывается на клиентах.
        $items = parent::getNavigationItems();
        foreach ($items as $item) {
            $item->isActiveWhen(fn (): bool => original_request()->routeIs(static::getRouteBaseName().'.*') && ! static::exclusiveRequested());
        }

        return [
            ...$items,
            NavigationItem::make(__('gshome.crm.exclusive.nav'))
                ->key(static::class.'.exclusive')
                ->group(static::getNavigationGroup())
                ->icon(Heroicon::OutlinedStar)
                ->sort(static::getNavigationSort())
                ->isActiveWhen(fn (): bool => static::exclusiveRequested() || MyObjects::exclusiveRequested())
                ->visible(fn (): bool => MyObjects::seesRent())
                ->url(fn (): string => static::exclusiveUrl()),
        ];
    }

    /** Адрес вкладки «Клиенты» раздела «Эксклюзив». */
    public static function exclusiveUrl(): string
    {
        return static::getUrl('index', ['filters' => ['exclusive' => ['isActive' => true]]]);
    }

    /** Открыт список клиентов с включённым фильтром эксклюзивов. */
    public static function exclusiveRequested(): bool
    {
        return original_request()->routeIs(static::getRouteBaseName().'.*')
            // Выключенный фильтр Livewire пишет в адрес строкой 'false'.
            && filter_var(data_get(original_request()->query('filters'), 'exclusive.isActive'), FILTER_VALIDATE_BOOLEAN);
    }

    public static function getModelLabel(): string
    {
        return __('gshome.crm.clients.model');
    }

    public static function getPluralModelLabel(): string
    {
        return __('gshome.crm.clients.plural');
    }

    public static function form(Schema $schema): Schema
    {
        return ClientForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return ClientForm::infolist($schema);
    }

    public static function table(Table $table): Table
    {
        return ClientsTable::configure($table);
    }

    /** Архив видит только владелец с включённым переключателем (Client::visibleTo). */
    public static function getEloquentQuery(): Builder
    {
        $user = Auth::user();

        $query = parent::getEloquentQuery();
        if (! $user instanceof User) {
            return $query->whereRaw('false');
        }

        // @phpstan-ignore method.notFound (scopeVisibleTo модели Client; parent отдаёт Builder<Model>)
        return $query->visibleTo($user);
    }

    public static function getRelations(): array
    {
        return [
            DealsRelationManager::class,
            JournalRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListClients::route('/'),
            'create' => CreateClient::route('/create'),
            'view' => ViewClient::route('/{record}'),
            'edit' => EditClient::route('/{record}/edit'),
        ];
    }
}
