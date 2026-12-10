<?php

namespace App\Telegram;

/** Исходящее сообщение: HTML-текст и необязательная inline-клавиатура (массив рядов кнопок Bot API). */
final readonly class OutgoingMessage
{
    /** @param  list<list<array<string, mixed>>>|null  $inlineKeyboard */
    public function __construct(
        public string $html,
        public ?array $inlineKeyboard = null,
    ) {}
}
