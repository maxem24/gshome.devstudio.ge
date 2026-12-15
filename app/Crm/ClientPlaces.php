<?php

namespace App\Crm;

use App\RealEstate\RealEstateClient;

/** Микрорайоны Тбилиси из тех же справочников, что фильтр объектов. */
final class ClientPlaces
{
    /**
     * @return array<string, string> `s:{id}` ⇒ «район · микрорайон», `d:{id}` ⇒ район без микрорайонов
     */
    public static function options(): array
    {
        $options = [];
        foreach (self::tree() as $district => $places) {
            foreach ($places as $key => $place) {
                $options[$key] = str_starts_with($key, 'd:') ? $district : $district.' · '.$place;
            }
        }

        return $options;
    }

    /**
     * Те же варианты для выпадающего списка, сгруппированные по районам.
     *
     * @return array<string, array<string, string>> район ⇒ [`s:{id}` ⇒ микрорайон]; район без микрорайонов ⇒ [`d:{id}` ⇒ район]
     */
    public static function grouped(): array
    {
        return self::tree();
    }

    /** @return array<string, array<string, string>> */
    private static function tree(): array
    {
        try {
            $client = app(RealEstateClient::class);
            $cities = $client->dictionary('cities');
        } catch (\Throwable) {
            return [];
        }

        $city = $cities->first(fn (array $row): bool => ($row['slug'] ?? null) === 'tbilisi') ?? $cities->first();
        if (! is_array($city) || ! isset($city['id'])) {
            return [];
        }

        try {
            $districts = $client->dictionary('districts', ['city_id' => (int) $city['id']]);
        } catch (\Throwable) {
            return [];
        }

        $tree = [];
        foreach ($districts as $district) {
            if (! is_array($district) || ! isset($district['id'])) {
                continue;
            }
            try {
                $subs = $client->dictionary('subdistricts', ['district_id' => (int) $district['id']]);
            } catch (\Throwable) {
                continue;
            }
            $title = RealEstateClient::title($district);
            if ($subs->isEmpty()) {
                $tree[$title]['d:'.(int) $district['id']] = $title;

                continue;
            }
            foreach ($subs as $sub) {
                if (is_array($sub) && isset($sub['id'])) {
                    $tree[$title]['s:'.(int) $sub['id']] = RealEstateClient::title($sub);
                }
            }
        }

        return $tree;
    }

    /**
     * @param  list<int>  $ids
     * @return list<string>
     */
    public static function labels(array $ids): array
    {
        $options = self::options();

        return array_map(
            fn (int $id): string => $options['s:'.$id] ?? '#'.$id,
            $ids,
        );
    }

    /**
     * @param  list<int>  $ids
     * @return list<string>
     */
    public static function districtLabels(array $ids): array
    {
        $options = self::options();

        return array_map(
            fn (int $id): string => $options['d:'.$id] ?? '#'.$id,
            $ids,
        );
    }
}
