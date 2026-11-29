<?php

namespace App\Portals\Exceptions;

/**
 * Запрос публикации ушёл, а ответа нет (обрыв, таймаут, 5xx): объявление могло появиться на портале.
 * Повторять нельзя — нужно проверить портал; черновик не удаляется.
 */
class PortalOutcomeUnknown extends PortalException
{
    public function __construct(string $message, public readonly int $applicationId)
    {
        parent::__construct($message);
    }
}
