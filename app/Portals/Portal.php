<?php

namespace App\Portals;

/** Портал, на который публикуем. Значение — то, что хранится в базе и ключ в PortalTables (там же его соответствие `myhome_ge` / `ss_ge` в API Real Estate). */
enum Portal: string
{
    case MyHome = 'myhome';
    case SsGe = 'ssge';

    /**
     * Кабинет агента на портале: окно «на счёте нет денег» и колокольчик ведут сюда. Адреса нужно проверить вживую
     * (01.12.2026): MyHome — список объявлений кабинета; ss.ge — «мои объявления», не проверен.
     */
    public const CABINET_URLS = [
        'myhome' => 'https://statements.myhome.ge/ru/user-profile/my-statements?referrer=myhome',
        'ssge' => 'https://home.ss.ge/ka/udzravi-qoneba/my-applications',
    ];

    public function label(): string
    {
        return $this === self::SsGe ? 'ss.ge' : 'MyHome';
    }

    public function cabinetUrl(): string
    {
        return self::CABINET_URLS[$this->value];
    }
}
