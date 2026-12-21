<?php

namespace App\Retention;

/** Что ответила проверка объекта на сайтах. Unknown — не «снято»: ничего не меняем и проверяем позже. */
enum SiteState: string
{
    case Active = 'active';
    case Removed = 'removed';
    case Unknown = 'unknown';
}
