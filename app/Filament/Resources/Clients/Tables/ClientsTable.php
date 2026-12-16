<?php

namespace App\Filament\Resources\Clients\Tables;

use App\Enums\ClientHousing;
use App\Enums\ClientTag;
use App\Filament\Resources\Clients\Schemas\ClientForm;
use App\Models\Client;
use App\Support\PhoneNumber;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ClientsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            // Номер вводят с пробелами: делить запрос на слова нельзя.
            ->splitSearchTerms(false)
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('first_name')
                    ->label(__('gshome.crm.clients.name'))
                    ->state(fn (Client $record): string => trim($record->first_name.' '.$record->last_name))
                    ->searchable(query: fn (Builder $query, string $search): Builder => self::searchName($query, $search))
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy('first_name', $direction)->orderBy('last_name', $direction)),
                TextColumn::make('phone_e164')
                    ->label(__('gshome.crm.clients.phone'))
                    ->placeholder('—')
                    ->searchable(query: fn (Builder $query, string $search): Builder => self::searchPhone($query, $search)),
                TextColumn::make('housing')
                    ->label(__('gshome.crm.clients.housing_label'))
                    ->badge()
                    ->placeholder('—'),
                TextColumn::make('reliability')
                    ->label(__('gshome.crm.clients.reliability'))
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => ClientForm::reliabilityLabel($state)),
                TextColumn::make('tags')
                    ->label(__('gshome.crm.clients.tags'))
                    ->badge()
                    ->state(fn (Client $record): array => $record->tagEnums())
                    ->toggleable(),
                TextColumn::make('exclusive_at')
                    ->label(__('gshome.crm.exclusive.badge'))
                    ->badge()
                    ->state(fn (Client $record): ?string => match (true) {
                        $record->exclusive_at !== null && $record->isRentSide() => __('gshome.crm.exclusive.badge'),
                        $record->probation_until !== null => __('gshome.crm.exclusive.probation_badge', ['date' => $record->probation_until->format('d.m.Y')]),
                        default => null,
                    })
                    ->color(fn (Client $record): string => $record->exclusive_at !== null ? 'warning' : 'info')
                    ->toggleable(),
                TextColumn::make('deleted_at')
                    ->label(__('gshome.crm.clients.archived'))
                    ->badge()
                    ->color('danger')
                    ->state(fn (Client $record): ?string => $record->trashed() ? __('gshome.crm.clients.archived') : null),
                TextColumn::make('created_at')
                    ->label(__('gshome.crm.clients.created_at'))
                    ->dateTime('d.m.Y')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('housing')
                    ->label(__('gshome.crm.clients.housing_label'))
                    ->options(ClientHousing::class),
                // Отметка у клиента без арендной пометки не показывается, пока пометку не вернут (спека 09.12).
                Filter::make('exclusive')
                    ->label(__('gshome.crm.exclusive.filter'))
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->whereNotNull('exclusive_at')
                        ->where(fn (Builder $q): Builder => $q->whereJsonContains('tags', ClientTag::Tenant->value)
                            ->orWhereJsonContains('tags', ClientTag::Landlord->value))),
                // Испытательный срок эксклюзива после сданной аренды (решение 17.12.2026).
                Filter::make('probation')
                    ->label(__('gshome.crm.exclusive.probation_filter'))
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->whereNotNull('probation_until')),
            ])
            ->recordActions([ViewAction::make()]);
    }

    /**
     * Телефон в любом виде: точное совпадение после нормализации плюс вхождение цифр,
     * чтобы находился и обрывок номера.
     *
     * @param  Builder<Client>  $query
     * @return Builder<Client>
     */
    private static function searchPhone(Builder $query, string $search): Builder
    {
        $exact = PhoneNumber::tryNormalize($search);
        $digits = preg_replace('/\D+/', '', $search) ?? '';

        return $query->where(function (Builder $inner) use ($exact, $digits): void {
            $inner->whereRaw('false');
            if ($exact !== null) {
                $inner->orWhere('phone_e164', $exact);
            }
            if (strlen($digits) >= 3) {
                $inner->orWhere('phone_e164', 'like', '%'.$digits.'%');
            }
        });
    }

    /**
     * @param  Builder<Client>  $query
     * @return Builder<Client>
     */
    private static function searchName(Builder $query, string $search): Builder
    {
        $like = '%'.addcslashes(trim($search), '%_\\').'%';

        return $query->where(function (Builder $inner) use ($like): void {
            $inner->where('first_name', 'ilike', $like)
                ->orWhere('last_name', 'ilike', $like)
                ->orWhereRaw("(first_name || ' ' || coalesce(last_name, '')) ilike ?", [$like]);
        });
    }
}
