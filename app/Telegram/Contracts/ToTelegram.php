<?php

namespace App\Telegram\Contracts;

use App\Models\User;
use App\Telegram\OutgoingMessage;

/**
 * Уведомление, которое умеет уходить в личный Telegram. Текст собирается в момент отправки из id в payload:
 * `null` из `toTelegram` или `fromTelegramPayload` значит «больше не актуально» — сообщение пропускается.
 */
interface ToTelegram
{
    public function toTelegram(User $notifiable): ?OutgoingMessage;

    /** @param  array<string, mixed>  $payload */
    public static function fromTelegramPayload(array $payload): ?static;

    /** Только id моделей и простые значения, без текста сообщения. @return array<string, mixed> */
    public function telegramPayload(): array;
}
