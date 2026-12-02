<?php

namespace App\Filament\Resources\Companies\Actions;

use App\Access\OrgAccess;
use App\Crm\Exceptions\CrmForbidden;
use App\Jobs\DeliverTelegramMessage;
use App\Models\Company;
use App\Models\TelegramMessage;
use App\Models\User;
use App\Telegram\Linking;
use App\Telegram\TelegramClient;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;

/**
 * Общий чат компании на её странице: привязать, тестовое сообщение, отвязать.
 * Кнопки не защита: каждое действие заново проверяет право на сервере (OrgAccess).
 */
final class CompanyChatActions
{
    /** @return array<int, Action> */
    public static function all(): array
    {
        return [self::link(), self::test(), self::unlink()];
    }

    public static function link(): Action
    {
        return Action::make('linkChat')
            ->label(__('gshome.telegram.company.link'))
            ->icon(Heroicon::OutlinedLink)
            ->modalDescription(__('gshome.telegram.company.link_description'))
            ->schema(fn (Company $record): array => [
                Select::make('telegram_locale')
                    ->label(__('gshome.telegram.company.locale'))
                    ->options(['ka' => 'ქართული', 'ru' => 'Русский', 'en' => 'English'])
                    ->default($record->telegram_locale)
                    ->required(),
            ])
            ->visible(fn (Company $record): bool => self::can($record) && app(TelegramClient::class)->enabled())
            ->action(function (Company $record, array $data): void {
                $user = self::user();
                try {
                    // Linking::companyLinkUrl сам проверяет OrgAccess::canManageCompanyChat.
                    $url = Linking::companyLinkUrl($user, $record);
                } catch (CrmForbidden $e) {
                    Notification::make()->danger()->title($e->getMessage())->send();

                    return;
                }

                $record->forceFill(['telegram_locale' => $data['telegram_locale']])->save();
                Notification::make()->success()->persistent()
                    ->title(__('gshome.telegram.company.link_ready'))
                    ->body($url)
                    ->actions([Action::make('open')->label(__('gshome.telegram.company.open_telegram'))->url($url, shouldOpenInNewTab: true)])
                    ->send();
            });
    }

    public static function test(): Action
    {
        return Action::make('testChat')
            ->label(__('gshome.telegram.company.test'))
            ->icon(Heroicon::OutlinedPaperAirplane)
            ->color('gray')
            ->visible(fn (Company $record): bool => self::can($record) && $record->canReceiveTelegram())
            ->action(function (Company $record): void {
                $user = self::user();
                if (! OrgAccess::canManageCompanyChat($user, $record) || ! $record->canReceiveTelegram()) {
                    Notification::make()->danger()->title(__('gshome.telegram.forbidden'))->send();

                    return;
                }

                $row = TelegramMessage::query()->create([
                    'kind' => TelegramMessage::KIND_TEST,
                    'user_id' => $user->id,
                    'company_id' => $record->id,
                    'chat_id' => (int) $record->telegram_chat_id,
                ]);
                DeliverTelegramMessage::dispatch($row->id)->afterCommit();

                Notification::make()->success()->title(__('gshome.telegram.company.test_sent'))->send();
            });
    }

    public static function unlink(): Action
    {
        return Action::make('unlinkChat')
            ->label(__('gshome.telegram.company.unlink'))
            ->icon(Heroicon::OutlinedLinkSlash)
            ->color('danger')
            ->requiresConfirmation()
            ->visible(fn (Company $record): bool => self::can($record) && $record->telegram_chat_id !== null)
            ->action(function (Company $record): void {
                $user = self::user();
                if (! OrgAccess::canManageCompanyChat($user, $record)) {
                    Notification::make()->danger()->title(__('gshome.telegram.forbidden'))->send();

                    return;
                }

                Linking::unlinkCompany($record, 'manual', null, $user);
                Notification::make()->success()->title(__('gshome.telegram.company.unlinked'))->send();
            });
    }

    private static function can(Company $company): bool
    {
        $user = Auth::user();

        return $user instanceof User && OrgAccess::canManageCompanyChat($user, $company);
    }

    private static function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
