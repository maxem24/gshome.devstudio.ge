<?php

namespace App\Notifications\Channels;

use App\Jobs\DeliverTelegramMessage;
use App\Models\TelegramMessage;
use App\Models\User;
use App\Telegram\Contracts\ToTelegram;
use App\Telegram\Telegram;
use App\Telegram\TelegramClient;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Канал уведомлений Telegram: только ставит задачу. Любой сбой (Redis, база) — в report(), CRM-действие не ломается.
 */
class TelegramChannel
{
    public function __construct(private readonly TelegramClient $client) {}

    public function send(User $notifiable, Notification&ToTelegram $notification): void
    {
        try {
            if (Telegram::isMuted() || ! $this->client->enabled() || ! $notifiable->canReceiveTelegram()) {
                return;
            }

            $chatId = (int) $notifiable->telegram_chat_id;
            $type = $notification::class;
            $payload = $notification->telegramPayload();

            DB::afterCommit(function () use ($notifiable, $chatId, $type, $payload): void {
                $row = null;
                try {
                    $row = TelegramMessage::query()->create([
                        'kind' => TelegramMessage::KIND_PERSONAL,
                        'user_id' => $notifiable->id,
                        'chat_id' => $chatId,
                        'notification_type' => $type,
                        'notification_payload' => $payload,
                    ]);

                    DeliverTelegramMessage::dispatch($row->id)->afterCommit();
                } catch (Throwable $e) {
                    report($e);
                    // Строка есть, а задачи нет: не оставляем её висеть «ждёт».
                    try {
                        $row?->forceFill(['status' => TelegramMessage::FAILED, 'error' => 'enqueue failed'])->save();
                    } catch (Throwable $inner) {
                        report($inner);
                    }
                }
            });
        } catch (Throwable $e) {
            report($e);
        }
    }
}
