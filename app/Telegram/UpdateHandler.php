<?php

namespace App\Telegram;

use App\Models\Company;
use App\Models\User;
use Throwable;

/**
 * Входящие обновления Telegram (webhook и telegram:poll): привязка по /start, /stop,
 * «бота удалили из чата», превращение группы в супергруппу. Всё прочее игнорируется без записи.
 * Ответы на /start и /stop уходят сразу, без очереди: в них нет данных клиентов.
 */
class UpdateHandler
{
    public function __construct(private readonly TelegramClient $client) {}

    /** @param  array<string, mixed>  $update */
    public function handle(array $update): void
    {
        if (is_array($update['callback_query'] ?? null)) {
            $this->callback($update['callback_query']);

            return;
        }

        if (is_array($update['my_chat_member'] ?? null)) {
            $this->botMembership($update['my_chat_member']);

            return;
        }

        if (is_array($update['message'] ?? null)) {
            $this->message($update['message']);
        }
    }

    /** @param  array<string, mixed>  $callback */
    private function callback(array $callback): void
    {
        $id = $callback['id'] ?? null;
        if (! is_string($id) || $id === '') {
            return;
        }

        // Кнопки исходов (Task 8) подключатся здесь; пока любая кнопка неизвестна.
        $this->safely(fn () => $this->client->answerCallbackQuery($id, __('telegram.link.unknown_button')));
    }

    /** @param  array<string, mixed>  $member */
    private function botMembership(array $member): void
    {
        $chat = $member['chat'] ?? null;
        $status = is_array($member['new_chat_member'] ?? null) ? ($member['new_chat_member']['status'] ?? null) : null;
        if (! is_array($chat) || ! in_array($status, ['left', 'kicked'], true)) {
            return;
        }

        $chatId = $chat['id'] ?? null;
        if (! is_int($chatId)) {
            return;
        }

        if (($chat['type'] ?? null) === 'private') {
            $user = User::query()->where('telegram_chat_id', $chatId)->first();
            if ($user !== null) {
                Linking::unlinkUser($user, 'chat_gone');
            }

            return;
        }

        if (in_array($chat['type'] ?? null, ['group', 'supergroup'], true)) {
            $company = Company::query()->where('telegram_chat_id', $chatId)->first();
            if ($company !== null) {
                Linking::unlinkCompany($company, 'chat_gone', $chatId);
            }
        }
    }

    /** @param  array<string, mixed>  $message */
    private function message(array $message): void
    {
        $chat = $message['chat'] ?? null;
        if (! is_array($chat) || ! is_int($chat['id'] ?? null)) {
            return;
        }

        $new = $message['migrate_to_chat_id'] ?? null;
        if (is_int($new)) {
            Linking::migrateChat($chat['id'], $new);

            return;
        }

        $text = $message['text'] ?? null;
        if (! is_string($text) || ! preg_match('~^/(start|stop)(?:@(\w+))?(?:\s+(\S+))?\s*$~u', trim($text), $m)) {
            return;
        }

        $addressed = $m[2] ?? '';
        $bot = ltrim((string) config('telegram.username'), '@');
        if ($addressed !== '' && strcasecmp($addressed, $bot) !== 0) {
            return;
        }

        $from = is_array($message['from'] ?? null) ? $message['from'] : [];
        $code = $m[3] ?? '';

        if ($m[1] === 'stop') {
            if (($chat['type'] ?? null) === 'private') {
                $this->stop($chat['id']);
            }

            return;
        }

        $this->start($code, $chat, $from);
    }

    /**
     * @param  array<string, mixed>  $chat
     * @param  array<string, mixed>  $from
     */
    private function start(string $code, array $chat, array $from): void
    {
        $chatId = (int) $chat['id'];

        if ($code === '') {
            if (($chat['type'] ?? null) === 'private') {
                $this->reply($chatId, __('telegram.link.hint'));
            }

            return;
        }

        $result = Linking::consume($code, $chat, $from);

        $text = match (true) {
            $result->is(LinkResult::USER_LINKED) => __('telegram.link.user_linked', [], $result->user?->locale->value),
            $result->is(LinkResult::COMPANY_LINKED) => __('telegram.link.company_linked', ['company' => e((string) $result->company?->name)], $result->user?->locale->value),
            $result->is(LinkResult::WRONG_CHAT_TYPE) => __('telegram.link.wrong_chat_type'),
            $result->is(LinkResult::NOT_ALLOWED) => __('telegram.link.not_allowed'),
            default => __('telegram.link.expired'),
        };

        $this->reply($chatId, $text);
    }

    private function stop(int $chatId): void
    {
        $user = User::query()->where('telegram_chat_id', $chatId)->first();
        if ($user === null) {
            $this->reply($chatId, __('telegram.link.stop_none'));

            return;
        }

        Linking::unlinkUser($user, 'stopped', $user);
        $this->reply($chatId, __('telegram.link.stopped', [], $user->locale->value));
    }

    private function reply(int $chatId, string $text): void
    {
        $this->safely(fn () => $this->client->sendMessage($chatId, new OutgoingMessage($text)));
    }

    private function safely(callable $call): void
    {
        try {
            $call();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
