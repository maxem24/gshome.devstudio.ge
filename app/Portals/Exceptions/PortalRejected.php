<?php

namespace App\Portals\Exceptions;

/** Данные не приняты: ответ 422 портала или проверка до отправки (нет телефона, неизвестна сделка). */
class PortalRejected extends PortalException
{
    /** @param  array<string, list<string>>  $errors  поле → тексты ошибок */
    public function __construct(string $message, public readonly array $errors = [])
    {
        parent::__construct($message);
    }
}
