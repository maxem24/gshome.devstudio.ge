<?php

namespace App\Filament\Widgets;

use App\Models\User;
use App\Telegram\TelegramClient;
use Filament\Widgets\Widget;
use Illuminate\Support\Facades\Auth;

/** Баннер на главной: личный Telegram не привязан, а бот настроен. Пропадает после привязки. */
class TelegramLinkBanner extends Widget
{
    protected string $view = 'filament.widgets.telegram-link-banner';

    public function show(): bool
    {
        $user = Auth::user();

        return $user instanceof User
            && app(TelegramClient::class)->enabled()
            && $user->telegram_chat_id === null;
    }
}
