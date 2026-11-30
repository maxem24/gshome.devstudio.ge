<?php

namespace App\Portals;

/** Состояние учётки агента на портале. Значение хранится в базе (CHECK в миграции). */
enum PortalAccountStatus: string
{
    case Unchecked = 'unchecked';
    case Checking = 'checking';
    case Ok = 'ok';
    case AuthFailed = 'auth_failed';
    case Unavailable = 'unavailable';
    case PhoneNotApproved = 'phone_not_approved';

    /** Блокирует ли состояние публикацию: портал недоступен или не проверен — не повод, не пускаем только заведомо плохие. */
    public function blocksPublishing(): bool
    {
        return in_array($this, [self::AuthFailed, self::PhoneNotApproved], true);
    }
}
