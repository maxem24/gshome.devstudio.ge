<?php

namespace App\Portals\Exceptions;

use App\Portals\PortalError;

/** Данные не приняты: ответ 422 портала или проверка до отправки (нет телефона, неизвестна сделка). */
class PortalRejected extends PortalException
{
    /** @param  array<string, list<string>>  $errors  поле → тексты ошибок */
    public function __construct(string $message, public readonly array $errors = [])
    {
        parent::__construct($message);
    }

    /**
     * Известный отказ по ключу перевода; текст исключения — по-русски.
     *
     * @param  array<string, mixed>  $params
     */
    public static function because(string $key, array $params = []): self
    {
        return (new self(PortalError::text($key, $params, 'ru')))->withKey($key, $params);
    }
}
