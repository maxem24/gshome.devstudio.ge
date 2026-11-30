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

    /** Обратный поиск: ключ таблицы по id портала. Неизвестный id — null. */
    public static function slug(string $portal, string $table, mixed $id): ?string
    {
        if (! is_int($id) && ! (is_string($id) && ctype_digit($id))) {
            return null;
        }
        $found = array_search((int) $id, (array) config("portals.{$portal}.{$table}", []), true);

        return is_string($found) ? $found : null;
    }
}
