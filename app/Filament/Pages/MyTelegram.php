<?php

namespace App\Filament\Pages;

use App\Crm\Exceptions\CrmForbidden;
use App\Models\User;
use App\Telegram\Linking;
use App\Telegram\TelegramClient;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;

/**
 * Мой Telegram: статус личной привязки, «Привязать» (одноразовая ссылка на бота) и «Отвязать».
 * Не в главном меню: пункт в меню пользователя (AdminPanelProvider).
 */
class MyTelegram extends Page
{
    protected string $view = 'filament.pages.my-telegram';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPaperAirplane;

    protected static ?string $slug = 'my-telegram';

    protected static bool $shouldRegisterNavigation = false;

    /** Выданная ссылка; код в ней одноразовый и живёт 15 минут. */
    public ?string $linkUrl = null;

    public static function canAccess(): bool
    {
        return Auth::user() instanceof User && app(TelegramClient::class)->enabled();
    }

    public function getTitle(): string
    {
        return __('gshome.telegram.my.title');
    }

    public static function getNavigationLabel(): string
    {
        return __('gshome.telegram.my.title');
    }

    public function link(): void
    {
        $this->linkUrl = Linking::userLinkUrl($this->viewer());
    }

    public function unlink(): void
    {
        $user = $this->viewer();

        try {
            Linking::unlinkUser($user, 'manual', $user);
        } catch (CrmForbidden $e) {
            Notification::make()->danger()->title($e->getMessage())->send();

            return;
        }

        $this->linkUrl = null;
        Notification::make()->success()->title(__('gshome.telegram.my.unlinked'))->send();
    }

    public function linked(): bool
    {
        return $this->viewer()->fresh()?->telegram_chat_id !== null;
    }

    public function viewer(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
