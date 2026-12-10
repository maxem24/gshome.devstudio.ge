<?php

namespace App\Portals;

use App\RealEstate\RealEstateClient;

/**
 * Таблицы «slug Real Estate → код портала» из `GET /dictionaries/portal-codes` (RealEstateClient::portalCodes()).
 * Своей копии у GS Home нет. Неизвестное значение — null, без догадок. Real Estate недоступен и последнего годного
 * ответа нет — исключение RealEstateException: его бросают только клиенты порталов внутри задачи публикации.
 */
final class PortalTables
{
    /** Наш ключ портала → ключ в ответе Real Estate. */
    private const SITES = ['myhome' => 'myhome_ge', 'ssge' => 'ss_ge'];

    /** @param  'myhome'|'ssge'  $portal */
    public static function id(string $portal, string $table, ?string $key): ?int
    {
        if ($key === null) {
            return null;
        }
        $id = self::table($portal, $table)[$key] ?? null;

        return is_int($id) ? $id : null;
    }

    /**
     * Ключи таблицы, у которых есть код портала.
     *
     * @param  'myhome'|'ssge'  $portal
     * @return list<string>
     */
    public static function known(string $portal, string $table): array
    {
        return array_values(array_map(strval(...), array_keys(array_filter(self::table($portal, $table), is_int(...)))));
    }

    /** Обратный поиск: ключ таблицы по id портала. Неизвестный id — null. */
    public static function slug(string $portal, string $table, mixed $id): ?string
    {
        if (! is_int($id) && ! (is_string($id) && ctype_digit($id))) {
            return null;
        }
        $found = array_search((int) $id, self::table($portal, $table), true);

        return is_string($found) ? $found : null;
    }

    /** @return array<array-key, mixed> */
    private static function table(string $portal, string $table): array
    {
        $site = self::SITES[$portal] ?? null;
        if ($site === null) {
            return [];
        }
        $rows = app(RealEstateClient::class)->portalCodes()[$site][$table] ?? null;

        return is_array($rows) ? $rows : [];
    }
}
