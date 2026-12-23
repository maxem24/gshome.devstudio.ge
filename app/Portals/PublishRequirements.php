<?php

namespace App\Portals;

use App\Portals\Exceptions\PortalRejected;
use App\Portals\MyHome\MyHomeMapper;
use App\Portals\SsGe\SsGeMapper;
use App\RealEstate\Exceptions\RealEstateException;

/**
 * Поля, без которых портал не публикует (черновик их не требует). Список ведёт маппер портала
 * (missingForPublish), им же пользуется его assertCompleteForPublish перед запросом публикации.
 */
final class PublishRequirements
{
    /**
     * Тип объекта, который пока не публикуем вовсе: участок (назначения участка Real Estate не отдаёт, а порталы его
     * требуют) и коммерция, пока в portal-codes нет таблицы `commercial_types`. Появится — откроется само.
     *
     * @return ?string ключ отказа gshome.portals.errors.* (параметр portal); null — публиковать можно
     *
     * @throws RealEstateException кодов порталов не прочитать
     */
    public static function closed(Portal $portal, string $propertyType): ?string
    {
        return match (true) {
            $propertyType === 'land' => 'gshome.portals.errors.land_in_cabinet',
            $propertyType === 'commercial' && PortalTables::known($portal->value, 'commercial_types') === [] => 'gshome.portals.errors.commercial_not_ready',
            default => null,
        };
    }

    /**
     * @throws PortalRejected
     * @throws RealEstateException
     */
    public static function assertOpen(Portal $portal, ListingDraft $draft): void
    {
        $closed = self::closed($portal, $draft->propertyType);
        if ($closed !== null) {
            throw PortalRejected::because($closed, ['portal' => $portal->label()]);
        }
    }

    /** @return list<string> ключи полей gshome.portals.errors.field.*; пусто — публиковать можно */
    public static function missing(Portal $portal, ListingDraft $draft): array
    {
        return match ($portal) {
            Portal::MyHome => app(MyHomeMapper::class)->missingForPublish($draft),
            Portal::SsGe => app(SsGeMapper::class)->missingForPublish($draft),
        };
    }
}
