<?php

namespace App\Notifications;

use App\Models\User;
use Filament\Notifications\Notification;
use Illuminate\Notifications\Notification as BaseNotification;

/** Telegram сам отказал (человек заблокировал бота или удалил чат): привязка снята. Формат — база Filament. */
class TelegramUnlinked extends BaseNotification
{
    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toDatabase(User $notifiable): array
    {
        $locale = $notifiable->locale->value;

        return Notification::make()
            ->title(__('gshome.telegram.unlinked_title', [], $locale))
            ->body(__('gshome.telegram.unlinked_body', [], $locale))
            ->getDatabaseMessage();
    }
}
