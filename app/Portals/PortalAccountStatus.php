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

    /** ss.ge: агент не привязал программу JS Home Pro (проверка идёт её руками). */
    case NotBound = 'not_bound';

    /** ss.ge: программа агента не запущена или старой версии. */
    case CollectorOffline = 'collector_offline';

    /** ss.ge: просит SMS-код или капчу — программа их не проходит, агент проверяет вход в обычном браузере. */
    case NeedsHuman = 'needs_human';

    /** ss.ge: программа исчерпала лимит попыток входа (1 в час, 3 в сутки) — проверить позже. */
    case LoginLimit = 'login_limit';

    /** Блокирует ли состояние публикацию: портал недоступен или не проверен — не повод, не пускаем только заведомо плохие. */
    public function blocksPublishing(): bool
    {
        return in_array($this, [self::AuthFailed, self::PhoneNotApproved], true);
    }
}
