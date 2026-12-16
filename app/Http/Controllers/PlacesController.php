<?php

namespace App\Http\Controllers;

use App\RealEstate\DictionaryOptions;
use App\RealEstate\RealEstateClient;
use Illuminate\Http\JsonResponse;
use Throwable;

/**
 * Окно выбора места как на MyHome (решение 17.12.2026): города слева, районы с микрорайонами
 * справа. Справочники Real Estate, из кэша клиента API.
 */
final class PlacesController extends Controller
{
    /** Города и Тбилиси по умолчанию (по slug: названия на трёх языках). */
    public function cities(): JsonResponse
    {
        try {
            $rows = app(RealEstateClient::class)->dictionary('cities');
        } catch (Throwable) {
            return response()->json(['default' => null, 'cities' => []]);
        }
        $tbilisi = $rows->first(fn (mixed $r): bool => is_array($r) && ($r['slug'] ?? null) === 'tbilisi');

        return response()->json([
            'default' => is_array($tbilisi) ? (int) $tbilisi['id'] : null,
            'cities' => $rows->filter(fn (mixed $r): bool => is_array($r) && isset($r['id']))
                ->map(fn (array $r): array => [(int) $r['id'], RealEstateClient::title($r)])->values()->all(),
        ]);
    }

    public function districts(int $city): JsonResponse
    {
        $tree = [];
        foreach (self::pairs(fn (): array => DictionaryOptions::options('districts', ['city_id' => $city])) as [$id, $label]) {
            $tree[] = ['id' => $id, 'label' => $label, 'subs' => self::pairs(fn (): array => DictionaryOptions::options('subdistricts', ['district_id' => $id]))];
        }

        return response()->json($tree);
    }

    /**
     * @param  callable(): array<int, string>  $load
     * @return list<array{0: int, 1: string}>
     */
    private static function pairs(callable $load): array
    {
        try {
            $options = $load();
        } catch (Throwable) {
            return [];
        }
        $pairs = [];
        foreach ($options as $id => $label) {
            $pairs[] = [(int) $id, (string) $label];
        }

        return $pairs;
    }
}
