<?php

namespace App\Portals;

/**
 * «Дополнительная информация по умолчанию» (галочка окна публикации, ListingDraft::$defaultExtras): набор владельца,
 * который уходит на портал независимо от данных объявления. Состояние — «новый ремонт», здание — «новостройка» даже
 * поверх известных значений (решение 26.12.2026). Галочки нет — всё остаётся как в черновике.
 */
final class DefaultExtras
{
    private const CONDITION = 'newly_renovated';

    private const BUILDING_STATUS = 'new_building';

    /** ss.ge, «პროექტი»: 4 — «არასტანდარტული»; сайт спрашивает его только у квартиры. */
    public const SSGE_PROJECT = 4;

    /**
     * MyHome, id из GET /v1/statements/statement-parameters: блок «ქონების მახასიათებლები» и блок «ავეჯი და ტექნიკა».
     */
    private const MYHOME = [
        2, 3, 1, 9, 21, 24, 25, 26, 11, 47, 50, // интернет, ТВ, газ, камин, гостиная, вода, канализация, свет, телефон, кухня, кладовка
        10, 43, 44, 45, 46, 19, 20, 4, 16, 17, 18, // мебель, кровать, диван, стол, стулья, плита, духовка, кондиционер, холодильник, стиральная, посудомоечная
    ];

    /** Чего из набора MyHome не предлагает для типа объекта (тот же справочник, снято 26.12.2026). */
    private const MYHOME_ABSENT = [
        'land' => [9, 21, 11, 47, 50, 10, 43, 44, 45, 46, 19, 20, 4, 16, 17, 18],
        'commercial' => [47, 43, 44, 45, 46],
        'hotel' => [47, 44, 45, 46],
    ];

    /** ss.ge, «დამატებითი ინფორმაცია»: что форма сайта показывает для типа (код home.ss.ge, снято 26.12.2026). */
    private const SSGE = [
        'apartment' => ['balcony', 'basement', 'elevator', 'furniture', 'garage', 'heating', 'naturalGas', 'storage'],
        'house' => ['balcony', 'basement', 'furniture', 'garage', 'heating', 'naturalGas', 'storage'],
        'dacha' => ['balcony', 'basement', 'furniture', 'garage', 'heating', 'naturalGas', 'storage'],
        'commercial' => ['balcony', 'basement', 'furniture', 'garage', 'heating', 'naturalGas', 'storage'],
        'hotel' => ['balcony'],
        'land' => ['naturalGas'],
    ];

    /** Добавки к SSGE, которые зависят от сделки. */
    private const SSGE_BY_DEAL = [
        'sale' => [
            'apartment' => ['withBuiltInKitchen'], 'house' => ['withBuiltInKitchen'], 'dacha' => ['withBuiltInKitchen'],
            'commercial' => ['withBuiltInKitchen'], 'hotel' => ['furniture', 'withBuiltInKitchen'],
        ],
        'rent' => ['house' => ['elevator'], 'dacha' => ['elevator']],
    ];

    /** Черновик таким, каким он уходит на портал: с галочкой состояние и статус здания — из набора. */
    public static function apply(ListingDraft $draft): ListingDraft
    {
        if ($draft->defaultExtras !== true || $draft->propertyType === 'land') {
            return $draft;
        }

        return ListingDraft::fromArray(['condition' => self::CONDITION, 'buildingStatus' => self::BUILDING_STATUS] + $draft->toArray());
    }

    /** @return list<int> id для `parameters`; пусто — галочки нет */
    public static function myHomeParameters(ListingDraft $draft): array
    {
        return $draft->defaultExtras === true
            ? array_values(array_diff(self::MYHOME, self::MYHOME_ABSENT[$draft->propertyType] ?? []))
            : [];
    }

    /** @return array<string, true|int> поля тела ss.ge; пусто — галочки нет */
    public static function ssGeFields(ListingDraft $draft): array
    {
        if ($draft->defaultExtras !== true) {
            return [];
        }
        $names = [...(self::SSGE[$draft->propertyType] ?? []), ...(self::SSGE_BY_DEAL[$draft->dealType][$draft->propertyType] ?? [])];

        return array_fill_keys($names, true) + ($draft->propertyType === 'apartment' ? ['project' => self::SSGE_PROJECT] : []);
    }
}
