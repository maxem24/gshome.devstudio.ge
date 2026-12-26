<?php

namespace Tests\Support;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/** Ответы API Real Estate по формату ~/Sites/real-estate.devstudio.ge/docs/RealEstate/16_API.md. */
final class RealEstateFake
{
    public const URL = 'https://re.test/api/v1';

    public static function configure(bool $phoneFilters = true): void
    {
        config([
            'services.real_estate.url' => self::URL,
            'services.real_estate.key' => 'test-key',
            'services.real_estate.phone_filters' => $phoneFilters,
        ]);
    }

    /**
     * Ответ `GET /dictionaries/portal-codes` целиком (`{"data": {...}}`) — снимок с прода, tests/Fixtures/portals/portal-codes.json.
     *
     * @return array{data: array<string, array<string, array<string, int|string>>>}
     */
    public static function portalCodes(): array
    {
        return json_decode((string) file_get_contents(dirname(__DIR__).'/Fixtures/portals/portal-codes.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    /** Фейк HTTP-ответа `/dictionaries/portal-codes` (для тестов самого клиента и его сбоев). */
    public static function fakePortalCodes(): void
    {
        Http::fake(['*/dictionaries/portal-codes' => Http::response(self::portalCodes())]);
    }

    /**
     * Свежий ответ портал-кодов — сразу в кеш клиента: TestCase делает это каждому тесту, и мапперы не ходят в сеть
     * (а `Http::assertNothingSent()` остаётся честным). Кеш сбросили — запрос обслужит `fake()`.
     */
    public static function seedPortalCodes(): void
    {
        Cache::put('real-estate:portal-codes', self::portalCodes()['data'], 3600);
    }

    /** Ответ Real Estate без `commercial_types` (до выкладки его PR #98). */
    public static function seedPortalCodesWithoutCommercial(): void
    {
        $codes = self::portalCodes()['data'];
        unset($codes['myhome_ge']['commercial_types'], $codes['ss_ge']['commercial_types']);
        Cache::put('real-estate:portal-codes', $codes, 3600);
    }

    /** @return array<string, mixed> */
    public static function listing(array $overrides = []): array
    {
        return array_replace_recursive([
            'id' => 13, 'source' => 'ss_ge', 'source_url' => 'https://home.ss.ge/13', 'external_id' => '13',
            'status' => 'active', 'is_primary' => true, 'cluster' => null,
            'deal_type' => ['id' => 1, 'slug' => 'sale', 'title' => 'Продаётся'],
            'property_type' => ['id' => 1, 'slug' => 'apartment', 'title' => 'Квартира'],
            'city' => ['id' => 1, 'title' => 'Тбилиси'], 'district' => ['id' => 1, 'title' => 'Ваке-Сабуртало'], 'subdistrict' => null,
            'address' => 'Тбилиси, ул. Чавчавадзе, 10', 'lat' => 41.71, 'lng' => 44.77,
            'area_total' => 65.0, 'rooms' => 2, 'floor' => 5, 'floors_total' => 9,
            'price' => ['usd' => 90000.0, 'gel' => 243000.0, 'per_sqm_usd' => 1384.6, 'per_sqm_gel' => 3738.5, 'negotiable' => false],
            'title' => ['ka' => 'ბინა ვაკეში', 'en' => null, 'ru' => 'Квартира в Ваке'],
            'description' => ['ka' => 'აღწერა', 'en' => null, 'ru' => 'Описание'],
            'images' => [['url' => 'https://re.test/storage/1.webp', 'url_thumb' => 'https://re.test/storage/1_t.webp', 'is_main' => true, 'order' => 1]],
            'amenities' => [['id' => 1, 'slug' => 'elevator', 'title' => 'Лифт']],
            'subway_stations' => [],
            'seller' => ['is_owner' => true, 'is_agency' => false, 'agency_name' => null],
            'contact' => ['name' => 'Гиорги', 'phone' => '555123456', 'phone_e164' => '+995555123456', 'has_viber' => false, 'has_whatsapp' => true],
            'source_created_at' => '2026-10-05T10:00:00+00:00', 'source_updated_at' => '2026-10-06T10:00:00+00:00', 'updated_at' => '2026-10-06T10:00:00+00:00',
        ], $overrides);
    }

    /** @return array<string, mixed> */
    public static function page(array $listings, ?string $next = null, ?string $prev = null): array
    {
        return ['data' => $listings, 'links' => [], 'meta' => ['per_page' => 25, 'next_cursor' => $next, 'prev_cursor' => $prev, 'path' => self::URL.'/listings']];
    }

    /** @return list<array<string, mixed>> */
    public static function dealTypes(): array
    {
        return [
            ['id' => 1, 'slug' => 'sale', 'title_ka' => 'იყიდება', 'title_en' => 'Sale', 'title_ru' => 'Продаётся'],
            ['id' => 2, 'slug' => 'rent', 'title_ka' => 'ქირავდება', 'title_en' => 'Rent', 'title_ru' => 'Сдаётся'],
            ['id' => 3, 'slug' => 'daily_rent', 'title_ka' => 'დღიურად', 'title_en' => 'Daily', 'title_ru' => 'Посуточно'],
            ['id' => 4, 'slug' => 'pledge', 'title_ka' => 'გირავდება', 'title_en' => 'Pledge', 'title_ru' => 'Залог'],
        ];
    }

    /**
     * Ответ API на POST/GET /search-jobs (поле data). Для status=done добавляет listings.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function searchJob(array $overrides = []): array
    {
        $job = array_replace_recursive([
            'id' => '0b0e7d3a-5c1f-4a53-9a55-3a1f0c9d2e11', 'status' => 'queued', 'message' => 'Поиск идёт, обычно 1–3 мин',
            'pages_done' => 0, 'found' => 0, 'truncated' => false,
            'sites' => [
                'myhome_ge' => ['status' => 'queued', 'found' => 0, 'pages_done' => 0, 'message' => 'Поиск идёт'],
                'ss_ge' => ['status' => 'skipped', 'found' => 0, 'pages_done' => 0, 'message' => 'Для ss.ge нужен город или район'],
            ],
        ], $overrides);
        if ($job['status'] === 'done') {
            $job += ['listings' => []];
        }

        return $job;
    }

    /**
     * Ответ API на POST/GET актуализации (поле data) по 16_API_актуализация.md.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function refresh(array $overrides = []): array
    {
        return array_replace([
            'id' => '9f3c2a1e-7b4d-4c55-9a0e-1d2f3a4b5c6d', 'status' => 'queued', 'listing_id' => 13,
            'listings_total' => 1, 'listings_refreshing' => 1, 'truncated' => false, 'paused' => false,
            'eta_seconds' => 15, 'poll_after_ms' => 2000,
            'created_at' => '2026-10-27T20:15:00+04:00', 'deadline_at' => now()->addMinutes(10)->toIso8601String(),
            'items' => [[
                'id' => 13, 'source' => 'ss_ge', 'source_url' => 'https://home.ss.ge/13', 'status' => 'active',
                'outcome' => 'pending', 'checked_at' => null, 'deactivated_at' => null, 'error' => null, 'paused_until' => null,
            ]],
            'listing' => null,
        ], $overrides);
    }

    /**
     * Ответ POST/GET /imports (поле data) для ссылки на объявление; уже в базе — status done и listing_id.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function importListing(array $overrides = []): array
    {
        return array_replace([
            'kind' => 'listing', 'id' => '5d1e2f3a-4b5c-4d6e-8f70-112233445566', 'source' => 'myhome_ge', 'external_id' => '21345678',
            'url' => 'https://www.myhome.ge/pr/21345678/', 'status' => 'queued', 'listing_id' => null, 'message' => 'Сборщик откроет объявление',
        ], $overrides);
    }

    /**
     * Ответ POST /imports для ссылки на выдачу: внутри обычный поиск.
     *
     * @param  array<string, mixed>  $search  поверх searchJob()
     * @return array<string, mixed>
     */
    public static function importSearch(array $search = [], array $filters = ['deal_type_id' => 2, 'property_type_id' => 1, 'city_id' => 1]): array
    {
        return [
            'kind' => 'search', 'source' => 'ss_ge', 'url' => 'https://home.ss.ge/ka/udzravi-qoneba/l/bina/qiravdeba?cityIdList=95',
            'filters' => $filters, 'search' => self::searchJob($search),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $pages  ответы GET /listings по порядку (последний повторяется)
     * @param  array<int, array<string, mixed>>  $cards  id => объявление для GET /listings/{id}
     * @param  list<PromiseInterface>  $searchPosts  ответы POST /search-jobs по порядку (последний повторяется), напр. Http::response(['data' => searchJob()], 202)
     * @param  list<PromiseInterface|\Closure>  $searchGets  то же для GET /search-jobs/{id} (Closure — напр. Http::failedConnection())
     * @param  list<PromiseInterface>  $refreshPosts  ответы POST /listings/{id}/refresh по порядку (последний повторяется)
     * @param  list<PromiseInterface>  $refreshGets  то же для GET /listing-refreshes/{id}
     * @param  list<PromiseInterface>  $importPosts  ответы POST /imports по порядку (последний повторяется)
     * @param  list<PromiseInterface>  $importGets  то же для GET /imports/{id}
     * @param  list<string>  $imports  `imports` в GET /me — сайты, ссылки с которых принимаются
     * @param  list<PromiseInterface>  $phonePosts  ответы POST /listings/{id}/phone по порядку (последний повторяется)
     * @param  list<PromiseInterface>  $phoneGets  то же для GET /listing-phones/{id}
     */
    public static function fake(array $pages = [], array $cards = [], array $searchPosts = [], array $searchGets = [], array $refreshPosts = [], array $refreshGets = [], array $importPosts = [], array $importGets = [], array $imports = [], array $phonePosts = [], array $phoneGets = []): void
    {
        // Новые ответы — новое состояние API: короткий кеш клиента от прошлых ответов не должен их заслонять.
        Cache::flush();
        $pages = $pages ?: [self::page([])];
        $i = 0;
        $p = 0;
        $g = 0;
        $rp = 0;
        $rg = 0;
        $ip = 0;
        $ig = 0;
        $pp = 0;
        $pg = 0;
        Http::fake(function (Request $request) use (&$i, &$p, &$g, &$rp, &$rg, &$ip, &$ig, &$pp, &$pg, $pages, $cards, $searchPosts, $searchGets, $refreshPosts, $refreshGets, $importPosts, $importGets, $imports, $phonePosts, $phoneGets) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);

            return match (true) {
                $path === '/api/v1/dictionaries/portal-codes' => Http::response(self::portalCodes()),
                $path === '/api/v1/dictionaries/deal-types' => Http::response(['data' => self::dealTypes()]),
                $path === '/api/v1/dictionaries/amenities' => Http::response(['data' => [
                    ['id' => 1, 'slug' => 'elevator', 'title_ka' => 'ლიფტი', 'title_en' => 'Elevator', 'title_ru' => 'Лифт'],
                    ['id' => 2, 'slug' => 'gas', 'title_ka' => 'გაზი', 'title_en' => 'Gas', 'title_ru' => 'Газ'],
                ]]),
                $path === '/api/v1/dictionaries/districts' => Http::response(['data' => [
                    ['id' => 1, 'title_ka' => 'ვაკე-საბურთალო', 'title_en' => 'Vake-Saburtalo', 'title_ru' => 'Ваке-Сабуртало'],
                    ['id' => 2, 'title_ka' => 'გლდანი', 'title_en' => 'Gldani', 'title_ru' => 'Глдани'],
                    ['id' => 3, 'title_ka' => 'საბურთალო', 'title_en' => 'Saburtalo', 'title_ru' => 'Сабуртало'],
                    ['id' => 4, 'title_ka' => 'Vake', 'title_en' => 'Vake', 'title_ru' => 'Vake'],
                ]]),
                // Как в API: у conditions (и building-statuses) id нет, ключ — slug.
                $path === '/api/v1/dictionaries/conditions' => Http::response(['data' => [
                    ['slug' => 'white_frame', 'title_ka' => 'თეთრი კარკასი', 'title_en' => 'White frame', 'title_ru' => 'Белый каркас'],
                    ['slug' => 'newly_renovated', 'title_ka' => 'ახალი რემონტი', 'title_en' => 'Newly renovated', 'title_ru' => 'Свежий ремонт'],
                    // Нет кода ни у MyHome, ни у ss.ge: окно не должно его предлагать.
                    ['slug' => 'under_review', 'title_ka' => 'განხილვაში', 'title_en' => 'Under review', 'title_ru' => 'На рассмотрении'],
                ]]),
                $path === '/api/v1/dictionaries/commercial-types' => Http::response(['data' => [
                    ['slug' => 'trade', 'title_ka' => 'სავაჭრო', 'title_en' => 'Retail', 'title_ru' => 'Торговое'],
                    ['slug' => 'office', 'title_ka' => 'საოფისე', 'title_en' => 'Office', 'title_ru' => 'Офис'],
                    // У ss.ge кода нет: его окно не должно предлагать.
                    ['slug' => 'car_wash', 'title_ka' => 'ავტოსამრეცხაო', 'title_en' => 'Car wash', 'title_ru' => 'Автомойка'],
                ]]),
                $path === '/api/v1/dictionaries/building-statuses' => Http::response(['data' => [
                    ['slug' => 'old_building', 'title_ka' => 'ძველი აშენებული', 'title_en' => 'Old building', 'title_ru' => 'Старый дом'],
                    ['slug' => 'new_building', 'title_ka' => 'ახალი აშენებული', 'title_en' => 'New building', 'title_ru' => 'Новостройка'],
                ]]),
                str_starts_with($path, '/api/v1/dictionaries/') => Http::response(['data' => [
                    ['id' => 1, 'slug' => 'tbilisi', 'title_ka' => 'თბილისი', 'title_en' => 'Tbilisi', 'title_ru' => 'Тбилиси'],
                ]]),
                $path === '/api/v1/me' => Http::response(['data' => ['client' => 'GS Home', 'refresh_sources' => [], 'imports' => $imports]]),
                $path === '/api/v1/imports' && $importPosts !== [] => $importPosts[min($ip++, count($importPosts) - 1)],
                str_starts_with($path, '/api/v1/imports/') && $importGets !== [] => $importGets[min($ig++, count($importGets) - 1)],
                $path === '/api/v1/search-jobs' && $searchPosts !== [] => $searchPosts[min($p++, count($searchPosts) - 1)],
                str_starts_with($path, '/api/v1/search-jobs/') && $searchGets !== [] => $searchGets[min($g++, count($searchGets) - 1)],
                $request->method() === 'POST' && preg_match('#^/api/v1/listings/\d+/refresh$#', $path) && $refreshPosts !== [] => $refreshPosts[min($rp++, count($refreshPosts) - 1)],
                str_starts_with($path, '/api/v1/listing-refreshes/') && $refreshGets !== [] => $refreshGets[min($rg++, count($refreshGets) - 1)],
                $request->method() === 'POST' && preg_match('#^/api/v1/listings/\d+/phone$#', $path) && $phonePosts !== [] => $phonePosts[min($pp++, count($phonePosts) - 1)],
                str_starts_with($path, '/api/v1/listing-phones/') && $phoneGets !== [] => $phoneGets[min($pg++, count($phoneGets) - 1)],
                $path === '/api/v1/listings' => Http::response($pages[min($i++, count($pages) - 1)]),
                (bool) preg_match('#^/api/v1/listings/(\d+)$#', $path, $m) => isset($cards[(int) $m[1]])
                    ? Http::response(['data' => $cards[(int) $m[1]]])
                    : Http::response(['error' => ['code' => 'not_found', 'message' => 'Не найдено.']], 404),
                default => Http::response(['error' => ['code' => 'not_found']], 404),
            };
        });
    }
}
