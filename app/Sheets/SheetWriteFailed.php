<?php

namespace App\Sheets;

use RuntimeException;

/** Запись в Google Sheets не удалась. Текст короткий: без тела ответа Google и без ключа. */
final class SheetWriteFailed extends RuntimeException
{
    public function __construct(public readonly ?int $status, string $message = 'Google Sheets write failed')
    {
        parent::__construct($message.($status !== null ? " (HTTP $status)" : ''));
    }
}
