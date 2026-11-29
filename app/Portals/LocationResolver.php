<?php

namespace App\Portals;

use Illuminate\Support\Facades\Cache;
use Throwable;

/** Район / микрорайон / улица по названию через справочник портала, ответы — в кеше на сутки. */
final class LocationResolver
{
    public function resolve(string $portal, LocationSource $source, string $query): LocationMatch
    {
        $query = trim($query);
        if ($query === '') {
            return new LocationMatch(null, []);
        }

        try {
            $found = Cache::remember(
                'portals:location:'.$portal.':'.sha1(mb_strtolower($query)),
                now()->addDay(),
                fn (): array => $source->searchLocations($query),
            );
        } catch (Throwable) {
            // Портал лёг или не пустил: не ломаем окно публикации, агент выберет сам. Ошибку не кешируем.
            return new LocationMatch(null, []);
        }

        return new LocationMatch(count($found) === 1 ? $found[0]['id'] : null, $found);
    }
}
