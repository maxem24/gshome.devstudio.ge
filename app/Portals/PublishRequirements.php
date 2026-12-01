<?php

namespace App\Portals;

use App\Portals\MyHome\MyHomeMapper;
use App\Portals\SsGe\SsGeMapper;

/**
 * Поля, без которых портал не публикует (черновик их не требует). Список ведёт маппер портала
 * (missingForPublish), им же пользуется его assertCompleteForPublish перед запросом публикации.
 */
final class PublishRequirements
{
    /** @return list<string> ключи полей gshome.portals.errors.field.*; пусто — публиковать можно */
    public static function missing(Portal $portal, ListingDraft $draft): array
    {
        return match ($portal) {
            Portal::MyHome => app(MyHomeMapper::class)->missingForPublish($draft),
            Portal::SsGe => app(SsGeMapper::class)->missingForPublish($draft),
        };
    }
}
