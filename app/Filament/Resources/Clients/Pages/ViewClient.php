<?php

namespace App\Filament\Resources\Clients\Pages;

use App\Crm\Exceptions\CrmForbidden;
use App\Crm\Exclusives;
use App\Crm\Journal;
use App\Enums\ClientHousing;
use App\Enums\DealStatus;
use App\Filament\Resources\Clients\ClientResource;
use App\Livewire\RetentionAnswer;
use App\Models\Client;
use App\Models\RetentionCheck;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class ViewClient extends ViewRecord
{
    protected static string $resource = ClientResource::class;

    public function getTitle(): string
    {
        $record = $this->getRecord();

        return $record instanceof Client ? trim($record->first_name.' '.$record->last_name) : parent::getTitle();
    }

    /** Над карточкой — вопрос «ещё ищет?», если он задан. */
    public function content(Schema $schema): Schema
    {
        $client = $this->getRecord();
        $user = Auth::user();
        $asked = $user instanceof User && RetentionAnswer::shownFor(RetentionCheck::CLIENT, (int) $client->getKey(), $user);

        return $schema->components([
            Section::make()
                ->schema([Livewire::make(RetentionAnswer::class, ['type' => RetentionCheck::CLIENT, 'record' => (int) $client->getKey()])])
                ->visible($asked),
            $this->getInfolistContentComponent(),
            $this->getRelationManagersContentComponent(),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make()->visible(fn (Client $record): bool => ! $record->trashed() && (Auth::user()?->can('update', $record) ?? false)),
            Action::make('housing')
                ->label(__('gshome.crm.clients.housing_label'))
                ->visible(fn (Client $record): bool => ! $record->trashed())
                ->fillForm(fn (Client $record): array => ['housing' => $record->housing?->value])
                ->schema([
                    Select::make('housing')
                        ->label(__('gshome.crm.clients.housing_label'))
                        ->options(ClientHousing::class)
                        ->required(),
                ])
                ->action(function (Client $record, array $data): void {
                    // Select с options(enum) отдаёт сам enum, не строку. (string) на нём — 500.
                    $housing = $data['housing'];
                    $record->housing = $housing instanceof ClientHousing
                        ? $housing
                        : ClientHousing::from((string) $housing);
                    // Статус меняет любой, кто видит клиента: звонит агент без сделки, а клиенту уже не надо.
                    // От статуса зависит подбор для всей группы — поэтому след в журнале.
                    DB::transaction(function () use ($record): void {
                        $record->save();
                        Journal::record(Journal::CLIENT_UPDATED, $record);
                    });
                }),
            Action::make('toggleExclusive')
                ->label(fn (Client $record): string => $record->exclusive_at !== null ? __('gshome.crm.exclusive.button_off') : __('gshome.crm.exclusive.button_on'))
                ->icon(Heroicon::OutlinedStar)
                ->color('gray')
                ->visible(fn (Client $record): bool => ! $record->trashed() && $record->isRentSide() && (Auth::user()?->can('update', $record) ?? false))
                ->action(function (Client $record): void {
                    $user = Auth::user();
                    try {
                        abort_unless($user instanceof User, 403);
                        $on = app(Exclusives::class)->toggleClient($record, $user);
                        Notification::make()->title(__($on ? 'gshome.crm.exclusive.client_on' : 'gshome.crm.exclusive.client_off'))->success()->send();
                    } catch (CrmForbidden) {
                        Notification::make()->title(__('gshome.crm.exclusive.forbidden'))->danger()->send();
                    }
                }),
            Action::make('archive')
                ->label(__('gshome.crm.clients.to_archive'))
                ->color('danger')
                ->requiresConfirmation()
                ->modalDescription(__('gshome.crm.clients.archive_description'))
                ->visible(fn (Client $record): bool => ! $record->trashed() && (Auth::user()?->can('offerArchive', $record) ?? false))
                ->action(function (Client $record): void {
                    // Кнопка видна и при открытых сделках: отказываем здесь, с пояснением.
                    if ($record->deals()->where('status', DealStatus::Open)->exists()) {
                        Notification::make()->title(__('gshome.crm.clients.has_open_deals'))->danger()->send();

                        return;
                    }
                    abort_unless(Auth::user()?->can('archive', $record) ?? false, 403);
                    DB::transaction(function () use ($record): void {
                        $record->delete();
                        Journal::record(Journal::ARCHIVED, $record);
                    });
                    // Не владелец после архивации карточку уже не видит.
                    $this->redirect(ClientResource::getUrl('index'));
                }),
            Action::make('restore')
                ->label(__('gshome.crm.clients.restore'))
                ->visible(fn (Client $record): bool => $record->trashed() && (Auth::user()?->can('restore', $record) ?? false))
                ->action(function (Client $record): void {
                    abort_unless(Auth::user()?->can('restore', $record) ?? false, 403);
                    DB::transaction(function () use ($record): void {
                        $record->restore();
                        Journal::record(Journal::RESTORED, $record);
                    });
                    $this->refreshFormData(['deleted_at']);
                }),
        ];
    }
}
