<?php

namespace App\Filament\Resources\Clients\Schemas;

use App\Crm\ClientPlaces;
use App\Crm\ClientProfile;
use App\Crm\MatchRows;
use App\Enums\ClientHome;
use App\Enums\ClientHousing;
use App\Enums\ClientOccupant;
use App\Enums\ClientTag;
use App\Models\Client;
use App\Models\User;
use App\Support\PhoneNumber;
use Closure;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;

/** Создание и правка клиента, карточка. */
class ClientForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('phone')
                ->label(__('gshome.crm.clients.phone'))
                ->tel()
                ->required()
                // Номер меняется только через «новый человек на этом номере» при создании.
                ->visibleOn('create')
                ->maxLength(32)
                ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                    if (PhoneNumber::tryNormalize((string) $value) === null) {
                        $fail(__('gshome.crm.clients.phone_invalid'));
                    }
                }),
            TextInput::make('first_name')->label(__('gshome.crm.clients.first_name'))->required()->maxLength(255),
            TextInput::make('last_name')->label(__('gshome.crm.clients.last_name'))->maxLength(255),
            CheckboxList::make('tags')
                ->label(__('gshome.crm.clients.tags'))
                ->options(ClientTag::class)
                ->columns(2),
            Select::make('housing')
                ->label(__('gshome.crm.clients.housing_label'))
                ->options(ClientHousing::class)
                ->default(ClientHousing::Looking->value)
                ->required(),
            Select::make('reliability')
                ->label(__('gshome.crm.clients.reliability'))
                ->options(self::reliabilityOptions())
                ->default('unverified')
                ->required(),
            ...self::profileFields(),
        ]);
    }

    /**
     * Поля «Кого ищет». У собственника «кто будет жить» — несколько вариантов, а цены, района и комнат нет.
     *
     * @return list<Component>
     */
    public static function profileFields(bool $landlord = false): array
    {
        $fields = [
            Select::make('occupants')
                ->label(__('gshome.crm.clients.profile.occupants'))
                ->options(ClientOccupant::class)
                ->multiple($landlord)
                ->native(false)
                ->searchable(),
            TextInput::make('occupants_note')->label(__('gshome.crm.clients.profile.occupants_note'))->maxLength(200),
            TextInput::make('people')->label(__('gshome.crm.clients.profile.people'))->numeric()->minValue(1)->maxValue(30),
            Select::make('home')
                ->label(__('gshome.crm.clients.profile.home'))
                ->options(ClientHome::class)
                ->multiple()
                ->native(false)
                ->searchable(),
        ];
        // У собственника цена, район и комнаты — из объявления, в окне их нет.
        if (! $landlord) {
            $fields = [
                ...$fields,
                Select::make('subdistrict_ids')
                    ->label(__('gshome.crm.clients.profile.place'))
                    ->options(fn (): array => ClientPlaces::grouped())
                    // Вариантов больше 80, а Filament по умолчанию показывает 50 — Дидубе-Чугурети и дальше пропадали.
                    ->optionsLimit(500)
                    ->multiple()
                    ->native(false)
                    ->searchable(),
                TextInput::make('rooms_min')->label(__('gshome.crm.clients.profile.rooms_min'))->numeric()->minValue(1)->maxValue(20),
                TextInput::make('rooms_max')->label(__('gshome.crm.clients.profile.rooms_max'))->numeric()->minValue(1)->maxValue(20),
                TextInput::make('price_min')->label(__('gshome.crm.clients.profile.price_min'))->numeric()->minValue(0),
                TextInput::make('price_max')->label(__('gshome.crm.clients.profile.price_max'))->numeric()->minValue(0),
            ];
        }

        return [...$fields, Textarea::make('note')->label(__('gshome.crm.clients.profile.note'))->maxLength(2000)->columnSpanFull()];
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            TextEntry::make('phone_e164')->label(__('gshome.crm.clients.phone'))->placeholder('—')
                // Номер копируется, а не набирается по нажатию (запрос клиента 15.12.2026).
                ->copyable(),
            TextEntry::make('first_name')->label(__('gshome.crm.clients.first_name')),
            TextEntry::make('last_name')->label(__('gshome.crm.clients.last_name'))->placeholder('—'),
            TextEntry::make('tags')
                ->label(__('gshome.crm.clients.tags'))
                ->badge()
                ->state(fn (Client $record): array => $record->tagEnums())
                ->placeholder('—'),
            TextEntry::make('reliability')
                ->label(__('gshome.crm.clients.reliability'))
                ->badge()
                ->formatStateUsing(fn (?string $state): string => self::reliabilityLabel($state)),
            TextEntry::make('housing')
                ->label(__('gshome.crm.clients.housing_label'))
                ->badge()
                ->placeholder('—'),
            TextEntry::make('profile')
                ->label(__('gshome.crm.clients.profile_title'))
                ->state(fn (Client $record): array => ClientProfile::lines($record))
                ->listWithLineBreaks()
                ->placeholder('—')
                ->columnSpanFull(),
            ViewEntry::make('offers')
                ->hiddenLabel()
                ->view('filament.clients.offers')
                ->state(fn (Client $record): array => ($viewer = Auth::user()) instanceof User ? MatchRows::forClient($record, $viewer) : [])
                ->visible(fn (Client $record): bool => ! $record->trashed() && $record->housing === ClientHousing::Looking)
                ->columnSpanFull(),
            TextEntry::make('creator.name')->label(__('gshome.crm.clients.created_by'))->placeholder('—'),
            TextEntry::make('deleted_at')
                ->label(__('gshome.crm.clients.archived'))
                ->dateTime('d.m.Y H:i')
                ->visible(fn (Client $record): bool => $record->trashed()),
        ])->columns(2);
    }

    /** @return array<string, string> */
    public static function reliabilityOptions(): array
    {
        $options = [];
        foreach ((array) config('crm.reliability') as $key) {
            $options[(string) $key] = self::reliabilityLabel((string) $key);
        }

        return $options;
    }

    public static function reliabilityLabel(?string $key): string
    {
        return $key === null ? '—' : __('gshome.crm.clients.reliability_values.'.$key);
    }
}
