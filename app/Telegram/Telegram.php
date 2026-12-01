<?php

namespace App\Telegram;

/** Общий выключатель Telegram-рассылки (массовые операции, импорт): проверяется в момент постановки в очередь. */
final class Telegram
{
    private static int $depth = 0;

    public static function muted(callable $fn): mixed
    {
        self::$depth++;

        try {
            return $fn();
        } finally {
            self::$depth--;
        }
    }

    public static function isMuted(): bool
    {
        return self::$depth > 0;
    }
}
