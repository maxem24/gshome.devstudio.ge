<?php

namespace App\Telegram;

use App\Models\TelegramMessage;
use Closure;

/**
 * Единая доставка: перечитывает адресата, собирает текст в момент отправки, разбирает ошибки Bot API.
 * Повтор по времени (`release`) делает вызывающая джоба, сюда он приходит замыканием.
 */
class Delivery
{
    public function __construct(private readonly TelegramClient $client) {}

    /**
     * @param  callable(): ?OutgoingMessage  $render
     * @param  (Closure(int): void)|null  $release  отложить повтор на N секунд
     *
     * @throws TelegramError network/other — чтобы очередь повторила (счётчик `api_failures` растёт)
     */
    public function deliver(TelegramMessage $row, callable $render, ?Closure $release = null): void
    {
        $row->refresh();
        if ($row->status !== TelegramMessage::PENDING) {
            return;
        }

        if (! $this->client->enabled()) {
            $this->finish($row, TelegramMessage::SKIPPED, 'telegram disabled');

            return;
        }

        if (! $this->recipientStillValid($row)) {
            $this->finish($row, TelegramMessage::SKIPPED, 'recipient changed');

            return;
        }

        $message = $render();
        if ($message === null) {
            $this->finish($row, TelegramMessage::SKIPPED, 'not relevant anymore');

            return;
        }

        try {
            $messageId = $this->client->sendMessage($row->chat_id, $message);
        } catch (TelegramError $e) {
            $this->handleError($row, $e, $release);

            return;
        }

        $row->forceFill(['status' => TelegramMessage::SENT, 'message_id' => $messageId, 'sent_at' => now(), 'error' => null])->save();
    }

    private function recipientStillValid(TelegramMessage $row): bool
    {
        return match ($row->kind) {
            TelegramMessage::KIND_PERSONAL => $row->user !== null
                && $row->user->canReceiveTelegram()
                && $row->user->telegram_chat_id === $row->chat_id,
            TelegramMessage::KIND_COMPANY => $row->company !== null
                && $row->company->canReceiveTelegram()
                && $row->company->telegram_chat_id === $row->chat_id,
            default => true,
        };
    }

    private function handleError(TelegramMessage $row, TelegramError $e, ?Closure $release): void
    {
        switch ($e->kind) {
            case TelegramError::RATE_LIMITED:
                if ($release === null) {
                    $this->fail($row, $e);
                    throw $e;
                }
                $release(max(1, $e->retryAfter ?? 1));

                return;

            case TelegramError::MIGRATED:
                if ($e->newChatId !== null && $release !== null) {
                    Linking::migrateChat($row->chat_id, $e->newChatId);
                    $row->forceFill(['chat_id' => $e->newChatId])->save();
                    $release(1);

                    return;
                }
                $this->finish($row, TelegramMessage::FAILED, 'migrated');

                return;

            case TelegramError::CHAT_GONE:
                if ($row->kind === TelegramMessage::KIND_PERSONAL && $row->user !== null) {
                    Linking::unlinkUser($row->user, 'chat_gone');
                } elseif ($row->kind === TelegramMessage::KIND_COMPANY && $row->company !== null) {
                    Linking::unlinkCompany($row->company, 'chat_gone', onlyIfChatId: $row->chat_id);
                }
                $this->finish($row, TelegramMessage::FAILED, 'chat_gone');

                return;

            case TelegramError::BAD_REQUEST:
                $this->finish($row, TelegramMessage::FAILED, 'bad_request');

                return;

            default:
                $this->fail($row, $e);
                throw $e;
        }
    }

    /** Сбой, после которого очередь повторит: считаем и запоминаем причину (метод и код — без текста и URL). */
    private function fail(TelegramMessage $row, TelegramError $e): void
    {
        $row->forceFill(['api_failures' => $row->api_failures + 1, 'error' => $e->kind.': '.$e->getMessage()])->save();
    }

    private function finish(TelegramMessage $row, string $status, string $error): void
    {
        $row->forceFill(['status' => $status, 'error' => $error])->save();
    }
}
