<?php

namespace App\Portals;

/** Чтение таблиц соответствия из config/portals/*.php. Неизвестное значение — null, без догадок. */
final class PortalTables
{
    /** Названия городов в Real Estate (приходят на языке запроса) → ключ в таблице `cities`. */
    private const CITY_TITLES = [
        'tbilisi' => ['тбилиси', 'თბილისი', 'tbilisi'],
    ];

    /** @param  'myhome'|'ssge'  $portal */
    public static function id(string $portal, string $table, ?string $key): ?int
    {
        if ($key === null) {
            return null;
        }
        $id = config("portals.{$portal}.{$table}.{$key}");

        return is_int($id) ? $id : null;
    }

    public static function citySlug(?string $title): ?string
    {
        $title = mb_strtolower(trim((string) $title));
        foreach (self::CITY_TITLES as $slug => $titles) {
            if (in_array($title, $titles, true)) {
                return $slug;
            }
        }

        return null;
    }
}
