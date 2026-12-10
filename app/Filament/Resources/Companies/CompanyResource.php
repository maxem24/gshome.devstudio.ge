<?php

namespace App\Filament\Resources\Companies;

use App\Enums\Role;
use App\Filament\RelationManagers\JournalRelationManager;
use App\Filament\Resources\Companies\Pages\CreateCompany;
use App\Filament\Resources\Companies\Pages\EditCompany;
use App\Filament\Resources\Companies\Pages\ListCompanies;
use App\Filament\Resources\Companies\Pages\ViewCompany;
use App\Filament\Resources\Companies\RelationManagers\PhonesRelationManager;
use App\Filament\Resources\Companies\RelationManagers\UsersRelationManager;
use App\Models\Company;
use App\Models\User;
use App\Rules\UniqueCompanyName;
use App\Sheets\ListingSheet;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

class CompanyResource extends Resource
{
    protected static ?string $model = Company::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    protected static ?int $navigationSort = 1;

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('gshome.nav.org');
    }

    public static function getModelLabel(): string
    {
        return __('gshome.company.model');
    }

    public static function getPluralModelLabel(): string
    {
        return __('gshome.company.plural');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')
                ->label(__('gshome.company.name'))
                ->required()
                ->maxLength(255)
                ->rule(fn (?Company $record) => new UniqueCompanyName($record?->getKey())),
            // Google-таблица компании: строка после каждой публикации на портал (спека 09.12). Правит владелец группы.
            TextInput::make('google_spreadsheet_id')
                ->label(__('gshome.company.google_spreadsheet_id'))
                ->helperText(__('gshome.company.google_spreadsheet_help'))
                ->maxLength(100)
                ->regex('/^[A-Za-z0-9_-]+$/'),
            TextInput::make('google_sheet_name')
                ->label(__('gshome.company.google_sheet_name'))
                ->placeholder(ListingSheet::DEFAULT_SHEET)
                ->maxLength(100),
        ]);
    }

    /** Карточка компании: название и общий чат Telegram (название группы, язык сообщений). */
    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            TextEntry::make('name')->label(__('gshome.company.name')),
            TextEntry::make('telegram_chat_title')
                ->label(__('gshome.telegram.company.chat'))
                ->state(fn (Company $record): string => $record->telegram_chat_id === null
                    ? __('gshome.telegram.company.not_linked')
                    : (string) ($record->telegram_chat_title ?? __('gshome.telegram.company.linked'))),
            TextEntry::make('telegram_locale')
                ->label(__('gshome.telegram.company.locale'))
                ->state(fn (Company $record): string => strtoupper($record->telegram_locale))
                ->visible(fn (Company $record): bool => $record->telegram_chat_id !== null),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label(__('gshome.company.name'))->searchable()->sortable(),
                TextColumn::make('users_count')->label(__('gshome.company.people_count'))->counts('users'),
                TextColumn::make('phones_count')->label(__('gshome.company.phones_count'))->counts('phones'),
                TextColumn::make('archived_at')->label(__('gshome.company.archived_since'))->date()->placeholder('—'),
            ])
            ->filters([
                TernaryFilter::make('archived_at')->label(__('gshome.company.archive_filter'))->nullable(),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
                Action::make('archive')
                    ->label(__('gshome.company.to_archive'))
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription(__('gshome.company.archive_description'))
                    ->visible(fn (Company $record): bool => ! $record->isArchived() && (Auth::user()?->can('update', $record) ?? false))
                    ->action(fn (Company $record) => $record->update(['archived_at' => now()])),
                Action::make('restore')
                    ->label(__('gshome.company.restore'))
                    ->visible(fn (Company $record): bool => $record->isArchived() && (Auth::user()?->can('update', $record) ?? false))
                    ->action(fn (Company $record) => $record->update(['archived_at' => null])),
            ]);
    }

    /** Владельцу — все компании, владельцу компании — своя. */
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();
        $user = Auth::user();

        return $user instanceof User && $user->role === Role::Owner
            ? $query
            : $query->whereKey($user?->company_id);
    }

    public static function getRelations(): array
    {
        return [
            UsersRelationManager::class,
            PhonesRelationManager::class,
            JournalRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCompanies::route('/'),
            'create' => CreateCompany::route('/create'),
            'view' => ViewCompany::route('/{record}'),
            'edit' => EditCompany::route('/{record}/edit'),
        ];
    }
}
