<?php

namespace App\Telegram;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Клиент Telegram Bot API. Токен живёт только здесь: исключения HTTP-клиента не выходят наружу
 * (в их тексте URL с токеном), вместо них — TelegramError без previous.
 */
class TelegramClient
{
    public function enabled(): bool
    {
        return filled(config('telegram.token'));
    }

    /** @return int message_id отправленного сообщения */
    public function sendMessage(int $chatId, OutgoingMessage $m): int
    {
        $result = $this->call('sendMessage', ['chat_id' => $chatId] + $this->payload($m));

        return (int) data_get($result, 'message_id');
    }

    public function editMessageText(int $chatId, int $messageId, OutgoingMessage $m): void
    {
        $this->call('editMessageText', ['chat_id' => $chatId, 'message_id' => $messageId] + $this->payload($m));
    }

    public function answerCallbackQuery(string $id, string $text, bool $alert = false): void
    {
        $this->call('answerCallbackQuery', ['callback_query_id' => $id, 'text' => $text, 'show_alert' => $alert]);
    }

    /** @param  list<string>  $allowedUpdates */
    public function setWebhook(string $url, string $secret, array $allowedUpdates): void
    {
        $this->call('setWebhook', ['url' => $url, 'secret_token' => $secret, 'allowed_updates' => $allowedUpdates]);
    }

    /** @return list<array<string, mixed>> */
    public function getUpdates(int $offset, int $timeout): array
    {
        $result = $this->call('getUpdates', ['offset' => $offset, 'timeout' => $timeout], $timeout + 10);

        return is_array($result) ? array_values($result) : [];
    }

    /** @return array<string, mixed> */
    private function payload(OutgoingMessage $m): array
    {
        $payload = ['text' => $m->html, 'parse_mode' => 'HTML', 'link_preview_options' => ['is_disabled' => true]];

        if ($m->inlineKeyboard !== null) {
            $payload['reply_markup'] = ['inline_keyboard' => $m->inlineKeyboard];
        }

        return $payload;
    }

    /** @param  array<string, mixed>  $params */
    private function call(string $method, array $params, int $timeout = 10): mixed
    {
        if (! $this->enabled()) {
            throw new TelegramError("Telegram {$method} failed: disabled", TelegramError::OTHER);
        }

        try {
            $response = Http::timeout($timeout)
                ->asJson()
                ->post('https://api.telegram.org/bot'.config('telegram.token').'/'.$method, $params);
        } catch (ConnectionException) {
            throw new TelegramError("Telegram {$method} failed: network", TelegramError::NETWORK);
        } catch (Throwable) {
            throw new TelegramError("Telegram {$method} failed: other", TelegramError::OTHER);
        }

        if ($response->successful()) {
            return $response->json('result');
        }

        throw $this->errorFrom($method, $response);
    }

    private function errorFrom(string $method, Response $response): TelegramError
    {
        $status = $response->status();
        $message = "Telegram {$method} failed: {$status}";
        $description = strtolower((string) $response->json('description'));
        $retryAfter = $response->json('parameters.retry_after');
        $migrateTo = $response->json('parameters.migrate_to_chat_id');

        if ($status === 429) {
            return new TelegramError($message, TelegramError::RATE_LIMITED, retryAfter: is_numeric($retryAfter) ? (int) $retryAfter : null);
        }

        if ($status === 403) {
            return new TelegramError($message, TelegramError::CHAT_GONE);
        }

        if ($status === 400) {
            if (is_numeric($migrateTo)) {
                return new TelegramError($message, TelegramError::MIGRATED, newChatId: (int) $migrateTo);
            }

            if (str_contains($description, 'chat not found')) {
                return new TelegramError($message, TelegramError::CHAT_GONE);
            }

            return new TelegramError($message, TelegramError::BAD_REQUEST);
        }

        return new TelegramError($message, TelegramError::OTHER);
    }
}
