<?php

namespace App\RealEstate;

use App\Access\OrgAccess;
use App\Crm\Exceptions\CrmForbidden;
use App\Enums\Direction;
use App\Models\User;
use App\Money\NbgRates;
use App\RealEstate\Exceptions\RealEstateUnavailable;

/**
 * Форма поиска по сайтам → тело POST /search-jobs. Направление ставит GS Home по правам
 * смотрящего, форма его только сужает; чужое направление — отказ, запрос не уходит.
 */
final class SiteSearchRequest
{
    /** @var list<string> */
    private const IDS = ['district_id', 'subdistrict_id'];

    /**
     * @param  array<string, mixed>  $form  deal (sale|rent|null), city_id, district_id[], subdistrict_id[],
     *                                      property_type_id, price_usd_min/max, rooms[], bedrooms[], area_min/max
     * @return array<string, mixed>
     */
    public static function build(User $viewer, array $form): array
    {
        $body = ['deal_type_id' => self::dealTypeIds($viewer, $form['deal'] ?? null)];

        $city = self::id($form['city_id'] ?? null);
        $type = self::id($form['property_type_id'] ?? null);
        $body += $city !== null ? ['city_id' => [$city]] : [];
        $body += $type !== null ? ['property_type_id' => [$type]] : [];

        foreach (self::IDS as $key) {
            $ids = self::list($form[$key] ?? null, self::id(...));
            $body += $ids !== [] ? [$key => $ids] : [];
        }
        foreach (['rooms', 'bedrooms'] as $key) {
            $counts = self::list($form[$key] ?? null, fn (mixed $v): ?int => ($n = self::id($v)) !== null && $n <= 20 ? $n : null);
            $body += self::counts($key, $counts);
        }

        // Цена в лари (валюта сотрудника, решение 17.12.2026): поиск по сайтам знает только доллары —
        // переводим по курсу НБГ; курса нет — цену не передаём, чем искать не по той сумме.
        $rate = ($form['price_currency'] ?? 'USD') === 'GEL' ? app(NbgRates::class)->today() : null;
        foreach (['price_usd_min', 'price_usd_max', 'area_min', 'area_max'] as $key) {
            if (($form['price_currency'] ?? 'USD') === 'GEL' && str_starts_with($key, 'price')) {
                $gel = self::number($form[$key] ?? null);
                $form[$key] = $gel === null || $rate === null ? null : (int) round($gel / (float) $rate->rate);
            }
            $n = self::number($form[$key] ?? null);
            $body += $n !== null ? [$key => $n] : [];
        }

        return $body;
    }

    /**
     * В форме «5» значит «5+». API «5+» не принимает: одна «5+» — `rooms_min: 5`,
     * вместе с другими — точные значения, а хвост 5…10 перечислен. То же для спален
     * (`bedrooms` / `bedrooms_min`).
     *
     * @param  list<int>  $counts
     * @return array<string, mixed>
     */
    private static function counts(string $key, array $counts): array
    {
        $exact = array_values(array_filter($counts, fn (int $n): bool => $n < 5));
        if (count($exact) === count($counts)) {
            return $counts !== [] ? [$key => $counts] : [];
        }

        return $exact === [] ? ["{$key}_min" => 5] : [$key => [...$exact, 5, 6, 7, 8, 9, 10]];
    }

    /** @return list<int> */
    private static function dealTypeIds(User $viewer, mixed $deal): array
    {
        $allowed = OrgAccess::directions($viewer);
        if ($allowed === []) {
            throw new CrmForbidden('У человека нет направлений для поиска');
        }
        $chosen = null;
        if (filled($deal)) {
            $chosen = is_string($deal) ? Direction::tryFrom($deal) : null;
            // Осознанное отступление (02_Решения, 27.10): на сайтах можно искать и в другом направлении. Неизвестная сделка — подделка.
            if ($chosen === null) {
                throw new CrmForbidden('Неизвестная сделка');
            }
        }
        $ids = app(RealEstateClient::class)->dealTypeIds();

        return array_values(array_map(
            fn (Direction $d): int => $ids[$d->value] ?? throw new RealEstateUnavailable("Real Estate: нет типа сделки {$d->value}"),
            $chosen !== null ? [$chosen] : $allowed,
        ));
    }

    /**
     * @template T
     *
     * @param  \Closure(mixed): ?T  $cast
     * @return list<T>
     */
    private static function list(mixed $value, \Closure $cast): array
    {
        $out = [];
        foreach (is_array($value) ? $value : (filled($value) ? [$value] : []) as $v) {
            $c = $cast($v);
            if ($c !== null && ! in_array($c, $out, true)) {
                $out[] = $c;
            }
        }

        return $out;
    }

    /** Идентификатор — целое от 1, иначе «не задано». */
    private static function id(mixed $v): ?int
    {
        return (is_int($v) || (is_string($v) && preg_match('/^[1-9]\d{0,17}\z/', $v) === 1)) && (int) $v >= 1 ? (int) $v : null;
    }

    /** Число не меньше нуля, иначе «не задано». */
    private static function number(mixed $v): int|float|null
    {
        if (! (is_int($v) || is_float($v) || (is_string($v) && is_numeric($v))) || ! is_finite((float) $v) || (float) $v < 0) {
            return null;
        }

        return $v + 0;
    }
}
