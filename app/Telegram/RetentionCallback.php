<?php

namespace App\Telegram;

use App\Crm\Exceptions\CrmForbidden;
use App\Models\RetentionCheck;
use App\Models\User;
use App\Notifications\RetentionQuestion;
use App\Retention\RetentionChecks;
use App\Retention\RetentionClosed;
use Throwable;

/** Кнопка ответа на вопрос о сроке хранения: `rt:{check_id}:{ответ}`. Права и запись — в RetentionChecks::answer. */
class RetentionCallback
{
    public const PREFIX = 'rt:';

    public function __construct(private readonly TelegramClient $client, private readonly RetentionChecks $checks) {}

    /** @param  array<string, mixed>  $callbackQuery */
    public function handle(array $callbackQuery): void
    {
        $id = $callbackQuery['id'] ?? null;
        if (! is_string($id) || $id === '') {
            return;
        }
        $data = $callbackQuery['data'] ?? null;
        if (! is_string($data) || ! preg_match('~^rt:(\d{1,18}):([a-z]+)$~', $data, $m) || ! in_array($m[2], RetentionChecks::ANSWERS, true)
            || ($check = RetentionCheck::query()->find((int) $m[1])) === null) {
            $this->answer($id, __('telegram.unknown'));

            return;
        }
        $fromId = $callbackQuery['from']['id'] ?? null;
        $user = is_int($fromId) ? User::query()->where('telegram_chat_id', $fromId)->first() : null;
        if ($user === null || ! $user->canReceiveTelegram()) {
            $this->answer($id, __('telegram.outcome.not_linked'));

            return;
        }
        $locale = $user->locale->value;

        try {
            // Клиента без метки «ещё ищет» не закрывает: такой кнопки и нет, вместо неё выбор метки.
            if (! array_key_exists($m[2], RetentionQuestion::answersFor($check))) {
                throw new RetentionClosed;
            }
            $this->checks->answer($check, $m[2], $user);
        } catch (RetentionClosed) {
            $this->answer($id, __('retention.closed', [], $locale), true);

            return;
        } catch (CrmForbidden) {
            $this->answer($id, __('retention.forbidden', [], $locale), true);

            return;
        }

        $saved = __('retention.saved.'.(in_array($m[2], RetentionChecks::TAGS, true) ? RetentionChecks::STILL : $m[2]), [], $locale);
        $this->answer($id, $saved);
        $this->edit($callbackQuery, $check, $saved, $locale);
    }

    /** @param  array<string, mixed>  $callback */
    private function edit(array $callback, RetentionCheck $check, string $saved, string $locale): void
    {
        $chatId = $callback['message']['chat']['id'] ?? null;
        $messageId = $callback['message']['message_id'] ?? null;
        if (! is_int($chatId) || ! is_int($messageId)) {
            return;
        }
        try {
            $this->client->editMessageText($chatId, $messageId, new OutgoingMessage(
                e((new RetentionQuestion($check))->text($locale))."\n<b>".e($saved).'</b>',
            ));
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function answer(string $id, string $text, bool $alert = false): void
    {
        try {
            $this->client->answerCallbackQuery($id, $text, $alert);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
