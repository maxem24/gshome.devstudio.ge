<?php

namespace App\Sheets;

use App\Models\PortalPublication;
use App\Portals\ListingDraft;

/** Строка таблицы для публикации — в порядке ListingSheet::HEADER. */
final class PublicationSheetRow
{
    /** @return list<string> */
    public static function of(PortalPublication $publication): array
    {
        $draft = ListingDraft::fromArray($publication->payload);
        $price = $draft->currency === 'USD' ? $draft->priceUsd : $draft->priceGel;
        $street = trim(($draft->street ?? '').' '.($draft->streetNumber ?? ''));

        return [
            (string) $publication->pin?->listing_id,
            $publication->portal->value,
            $publication->external_number ?? '',
            $publication->external_url ?? '',
            $draft->dealType,
            self::number($price),
            $draft->currency,
            $draft->district ?? '',
            $street,
            $draft->rooms === null ? '' : (string) $draft->rooms,
            self::number($draft->areaTotal),
            $publication->contact_name ?? '',
            // Время Тбилиси, не часового пояса приложения (спека).
            ($publication->published_at ?? now())->copy()->timezone('Asia/Tbilisi')->format('Y-m-d H:i'),
        ];
    }

    private static function number(?float $value): string
    {
        return $value === null ? '' : rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
}
