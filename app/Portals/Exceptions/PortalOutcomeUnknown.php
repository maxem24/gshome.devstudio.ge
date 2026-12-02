<?php

namespace App\Portals\Exceptions;

/**
 * Запрос публикации ушёл, а ответа нет (обрыв, таймаут, 5xx, ответ без id): объявление могло появиться на портале.
 * Повторять нельзя — нужно проверить портал; черновик не удаляется. Бросается только вокруг самого запроса
 * публикации: сбой входа, 1010 и 4xx — известный исход, их классы прежние.
 */
class PortalOutcomeUnknown extends PortalException
{
    /** @param  ?string  $externalId  id объявления на портале, если он известен (ss.ge — id черновика); MyHome — null */
    public function __construct(string $message, public readonly ?string $externalId = null)
    {
        parent::__construct($message);
    }
}
