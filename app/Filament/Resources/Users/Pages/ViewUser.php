<?php

namespace App\Filament\Resources\Users\Pages;

use App\Access\OrgAccess;
use App\Filament\Resources\Users\Actions\UserActions;
use App\Filament\Resources\Users\UserResource;
use App\Models\PortalAccount;
use App\Models\User;
use App\Portals\Portal;
use App\Portals\PortalAccounts;
use App\Portals\PortalAccountStatus;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;

class ViewUser extends ViewRecord
{
    protected static string $resource = UserResource::class;

    /** В заголовке — имя человека, а не «Редактирование Человек». */
    public function getTitle(): string
    {
        $record = $this->getRecord();

        return $record instanceof User ? $record->name : parent::getTitle();
    }

    /** Под формой — секция «Порталы» (логин и состояние, без пароля) для тех, кому её вправе показать OrgAccess. */
    public function content(Schema $schema): Schema
    {
        return parent::content($schema)->components([
            $this->getFormContentComponent(),
            $this->portalsSection(),
            $this->getRelationManagersContentComponent(),
        ]);
    }

    private function portalsSection(): Section
    {
        return Section::make(__('gshome.portals.staff.section'))
            ->visible(fn (): bool => $this->canSeePortals())
            ->schema([
                View::make('filament.users.portal-accounts')->viewData(fn (): array => ['rows' => $this->portalRows()]),
                Actions::make(array_map(fn (Portal $portal): Action => $this->clearAction($portal), Portal::cases()))->key('portal-actions'),
            ]);
    }

    private function clearAction(Portal $portal): Action
    {
        $name = __('gshome.portals.name.'.$portal->value);

        return Action::make('clearPortal_'.$portal->value)
            ->label(__('gshome.portals.staff.clear').' · '.$name)
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading(__('gshome.portals.staff.clear_heading', ['portal' => $name]))
            ->modalDescription(__('gshome.portals.staff.clear_description'))
            ->visible(fn (): bool => $this->canClearPortals() && $this->account($portal) !== null)
            ->action(function () use ($portal): void {
                $account = $this->account($portal);
                $by = Auth::user();
                if ($account === null || ! $by instanceof User) {
                    return;
                }
                app(PortalAccounts::class)->clear($account, $by);
                Notification::make()->success()->title(__('gshome.portals.staff.cleared'))->send();
            });
    }

    /** @return list<array{name: string, login: string, status: string, checkedAt: ?string}> */
    private function portalRows(): array
    {
        $rows = [];
        foreach (Portal::cases() as $portal) {
            $account = $this->account($portal);
            if ($account === null) {
                continue;
            }
            $rows[] = [
                'name' => __('gshome.portals.name.'.$portal->value),
                'login' => $account->login,
                // Причину отказа входа статус не хранит: общий текст для неверного и нечитаемого пароля.
                'status' => __('gshome.portals.account_status.'.match (true) {
                    $account->status === PortalAccountStatus::AuthFailed => 'auth_failed_reenter',
                    // Вход прошёл, но номера сотрудника нет в GS Home — проблема не на портале.
                    $account->status === PortalAccountStatus::PhoneNotApproved
                        && $this->getRecord() instanceof User && app(PortalAccounts::class)->agentPhone($this->getRecord()) === null => 'no_phone_in_gshome_staff',
                    default => $account->status->value,
                }),
                'checkedAt' => $account->checked_at?->timezone(config('app.timezone'))->format('d.m.Y H:i'),
            ];
        }

        return $rows;
    }

    private function account(Portal $portal): ?PortalAccount
    {
        $record = $this->getRecord();

        return $record instanceof User ? app(PortalAccounts::class)->current($record, $portal) : null;
    }

    private function canSeePortals(): bool
    {
        $by = Auth::user();
        $record = $this->getRecord();

        return $by instanceof User && $record instanceof User && OrgAccess::canSeePortalAccountsOf($by, $record);
    }

    private function canClearPortals(): bool
    {
        $by = Auth::user();
        $record = $this->getRecord();

        return $by instanceof User && $record instanceof User && OrgAccess::canClearPortalAccountOf($by, $record);
    }

    protected function getHeaderActions(): array
    {
        return [EditAction::make(), ...UserActions::all()];
    }
}
