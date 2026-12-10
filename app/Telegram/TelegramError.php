<?php

namespace App\Telegram;

use RuntimeException;

/** Ошибка Bot API. Сообщение — только метод и код: ни URL (в нём токен), ни тела запроса или ответа. */
class TelegramError extends RuntimeException
{
    public const RATE_LIMITED = 'rate_limited';

    public const CHAT_GONE = 'chat_gone';

    public const MIGRATED = 'migrated';

    public const BAD_REQUEST = 'bad_request';

    public const NETWORK = 'network';

    public const OTHER = 'other';

    public function __construct(
        string $message,
        public readonly string $kind,
        public readonly ?int $retryAfter = null,
        public readonly ?int $newChatId = null,
    ) {
        parent::__construct($message);
    }
}
