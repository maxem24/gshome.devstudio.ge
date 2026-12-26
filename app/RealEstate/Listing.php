<?php

namespace App\RealEstate;

use App\Enums\Direction;
use App\Enums\SellerCategory;
use App\Models\User;
use App\Money\NbgRates;
use App\Money\PriceView;
use App\Support\PhoneNumber;
use Illuminate\Support\Carbon;

/** Объявление из API Real Estate (только чтение). */
final readonly class Listing
{
    /**
     * @param  list<array{url: string, url_thumb: ?string, is_main: bool}>  $images
     * @param  list<array{slug: string, title: string}>  $amenities
     * @param  list<string>  $subwayStations
     * @param  list<string>  $clusterPhonesE164
     * @param  list<array{id: int, source: string, source_url: ?string, seller_category: SellerCategory, agency_name: ?string, contact_name: ?string, phone_e164: ?string, price_usd: ?float, match?: ?array{type: string, confidence: int, explanation: ?string}}>  $clusterListings
     * @param  array{type: string, confidence: int, explanation: ?string}|null  $match  как объявление попало в группу дублей (`full`/`soft`)
     */
    public function __construct(
        public int $id,
        public string $source,
        public ?string $sourceUrl,
        public ?string $dealTypeSlug,
        public ?string $dealTypeTitle,
        public ?string $propertyType,
        public ?string $city,
        public ?string $district,
        public ?string $address,
        public ?float $lat,
        public ?float $lng,
        public ?float $areaTotal,
        public ?int $rooms,
        public ?int $floor,
        public ?int $floorsTotal,
        public ?int $bedrooms,
        public ?int $bathrooms,
        public ?float $ceilingHeight,
        public ?int $balconies,
        public ?float $areaKitchen,
        public ?float $yardArea,
        public ?int $buildYear,
        public ?string $condition,
        public ?string $buildingStatus,
        public ?float $priceUsd,
        public ?float $priceGel,
        public bool $negotiable,
        public ?string $title,
        public ?string $description,
        public array $images,
        public array $amenities,
        public array $subwayStations,
        public SellerCategory $sellerCategory,
        public ?string $agencyName,
        public ?string $contactName,
        public ?string $contactPhone,
        public ?string $contactPhoneE164,
        public bool $hasViber,
        public bool $hasWhatsapp,
        public ?int $clusterId,
        public int $clusterListingsCount,
        public array $clusterPhonesE164,
        public array $clusterListings,
        public ?Carbon $sourceCreatedAt,
        public bool $partial = false,
        public bool $refreshable = false,
        public ?array $match = null,
        public ?int $subdistrictId = null,
        public ?string $conditionSlug = null,
        public ?string $buildingStatusSlug = null,
        public ?string $commercialTypeSlug = null, // вид коммерческого помещения; null — не коммерция или на сайте не указан
        public ?string $propertyTypeSlug = null,
        public ?string $externalId = null,
        public ?int $cityId = null,
        public ?string $phoneFoundE164 = null,
        public ?int $districtId = null,
        /** Создано на портале; у ss.ge неизвестно (null). */
        public ?Carbon $publishedAt = null,
        /** Последнее поднятие или обновление на портале. */
        public ?Carbon $bumpedAt = null,
        /** Когда Real Estate впервые увидел объявление. */
        public ?Carbon $firstSeenAt = null,
        /** Самая ранняя дата выкладки среди других активных копий группы, если она раньше этой; иначе null. */
        public ?Carbon $olderDuplicateAt = null,
        /** Самое свежее обновление среди активных копий группы. */
        public ?Carbon $sortAt = null,
        /** Когда Real Estate последний раз открывал карточку объявления целиком; null — только строка списка (RE с 21.12). */
        public ?Carbon $cardSeenAt = null,
    ) {}

    /** Пояс, в котором агенту показываются даты портала. */
    public const TIMEZONE = 'Asia/Tbilisi';

    /**
     * Строки дат для агента: когда создано (или впервые замечено), когда обновлено на портале
     * и — если в группе есть копии, выложенные раньше, — с какой даты они есть.
     *
     * @return list<string>
     */
    public function dateLines(): array
    {
        return array_values(array_filter([$this->listedLine(), ...$this->otherDateLines()]));
    }

    /** Real Estate открывает страницы новых объявлений MyHome в окне 7 дней; позже дата сама уже не придёт. */
    private const DATE_PENDING_DAYS = 7;

    /** MyHome без даты публикации: она есть только на странице объявления, Real Estate дочитывает её позже. */
    public function datePending(): bool
    {
        return $this->source === 'myhome_ge' && $this->publishedAt === null
            && $this->firstSeenAt !== null && $this->firstSeenAt->greaterThan(now()->subDays(self::DATE_PENDING_DAYS));
    }

    /** Главная дата: создано на портале, иначе впервые замечено; у нового MyHome без даты — «уточняется». */
    public function listedLine(): ?string
    {
        $date = fn (Carbon $at): string => $at->format('d.m.Y');
        $ago = fn (Carbon $at): string => $at->copy()->locale(app()->getLocale())->diffForHumans();

        return match (true) {
            $this->publishedAt !== null => __('gshome.listings.dates.published', ['date' => $date($this->publishedAt), 'ago' => $ago($this->publishedAt)]),
            $this->datePending() => __('gshome.listings.dates.pending'),
            $this->firstSeenAt !== null => __('gshome.listings.dates.first_seen', ['date' => $date($this->firstSeenAt), 'ago' => $ago($this->firstSeenAt)]),
            default => null,
        };
    }

    /**
     * Остальные даты: впервые замечено (пока дата публикации уточняется), обновлено на портале, старшие дубли.
     *
     * @return list<string>
     */
    public function otherDateLines(): array
    {
        $date = fn (Carbon $at): string => $at->format('d.m.Y');
        $time = fn (Carbon $at): string => $at->format('d.m.Y H:i');

        $lines = [];
        if ($this->datePending() && $this->firstSeenAt !== null) {
            $ago = $this->firstSeenAt->copy()->locale(app()->getLocale())->diffForHumans();
            $lines[] = __('gshome.listings.dates.first_seen', ['date' => $date($this->firstSeenAt), 'ago' => $ago]);
        }
        if ($this->bumpedAt !== null && ($this->publishedAt === null || $this->bumpedAt->notEqualTo($this->publishedAt))) {
            $lines[] = __('gshome.listings.dates.bumped', ['date' => $time($this->bumpedAt)]);
        }
        if ($this->olderDuplicateAt !== null) {
            $lines[] = __('gshome.listings.dates.older_duplicate', ['date' => $date($this->olderDuplicateAt)]);
        }

        return $lines;
    }

    /** Мягкая склейка: не хватало комнат, этажности или микрорайона, совпали телефон / дом / цена (с 29.10). */
    public function isSoftMatch(): bool
    {
        return ($this->match['type'] ?? null) === 'soft';
    }

    /**
     * `match` из API → тип, уверенность и готовая фраза. Без типа — null (объявление без группы).
     *
     * @return array{type: string, confidence: int, explanation: ?string}|null
     */
    public static function match(mixed $m): ?array
    {
        if (! is_array($m) || ! is_string($m['type'] ?? null)) {
            return null;
        }

        return [
            'type' => $m['type'],
            'confidence' => (int) ($m['confidence'] ?? 100),
            'explanation' => is_string($m['explanation'] ?? null) && $m['explanation'] !== '' ? $m['explanation'] : null,
        ];
    }

    /** @param  array<string, mixed>  $d */
    /**
     * Даты из API (Real Estate с 14.12.2026: published_at / bumped_at / first_seen_at; с 17.12 — older_duplicate_at).
     * Пока Real Estate их не отдаёт — из source_*: у ss.ge source_created_at — это orderDate, то есть поднятие.
     *
     * @param  array<string, mixed>  $d
     * @return array{publishedAt: ?Carbon, bumpedAt: ?Carbon, firstSeenAt: ?Carbon, olderDuplicateAt: ?Carbon, sortAt: ?Carbon, cardSeenAt: ?Carbon}
     */
    private static function dates(array $d): array
    {
        $at = fn (string $key): ?Carbon => is_string($d[$key] ?? null) && $d[$key] !== ''
            ? Carbon::parse($d[$key])->setTimezone(self::TIMEZONE)
            : null;
        $ss = ($d['source'] ?? null) === 'ss_ge';
        $modern = array_key_exists('bumped_at', $d);

        return [
            'publishedAt' => $modern ? $at('published_at') : ($ss ? null : $at('source_created_at')),
            'bumpedAt' => $modern ? $at('bumped_at') : ($at('source_updated_at') ?? ($ss ? $at('source_created_at') : null)),
            'firstSeenAt' => $at('first_seen_at'),
            'olderDuplicateAt' => $at('older_duplicate_at'),
            'sortAt' => $at('sort_at'),
            'cardSeenAt' => $at('card_seen_at'),
        ];
    }

    public static function fromApi(array $d, string $locale): self
    {
        if (! isset($d['id'], $d['source'])) {
            throw new \UnexpectedValueException('в объявлении нет id или source');
        }
        $text = fn (?array $t): ?string => ($t[$locale] ?? null) ?: ($t['ka'] ?? null);
        $phone = $d['contact']['phone'] ?? null;
        $cluster = $d['cluster'] ?? null;

        $dates = self::dates($d);

        return new self(
            id: (int) $d['id'],
            source: (string) $d['source'],
            sourceUrl: self::safeUrl($d['source_url'] ?? null),
            dealTypeSlug: $d['deal_type']['slug'] ?? null,
            dealTypeTitle: $d['deal_type']['title'] ?? null,
            propertyType: $d['property_type']['title'] ?? null,
            city: $d['city']['title'] ?? null,
            district: $d['district']['title'] ?? null,
            address: $d['address'] ?? null,
            lat: isset($d['lat']) ? (float) $d['lat'] : null,
            lng: isset($d['lng']) ? (float) $d['lng'] : null,
            areaTotal: isset($d['area_total']) ? (float) $d['area_total'] : null,
            rooms: isset($d['rooms']) ? (int) $d['rooms'] : null,
            floor: isset($d['floor']) ? (int) $d['floor'] : null,
            floorsTotal: isset($d['floors_total']) ? (int) $d['floors_total'] : null,
            bedrooms: self::whole($d['bedrooms'] ?? null),
            bathrooms: self::whole($d['bathrooms'] ?? null),
            ceilingHeight: self::decimal($d['ceiling_height'] ?? null),
            balconies: self::whole($d['balconies'] ?? null),
            areaKitchen: self::decimal($d['area_kitchen'] ?? null),
            yardArea: self::decimal($d['yard_area'] ?? null),
            buildYear: self::whole($d['build_year'] ?? null),
            condition: self::text($d['condition'] ?? null),
            buildingStatus: self::text($d['building_status'] ?? null),
            priceUsd: isset($d['price']['usd']) ? (float) $d['price']['usd'] : null,
            priceGel: isset($d['price']['gel']) ? (float) $d['price']['gel'] : null,
            negotiable: (bool) ($d['price']['negotiable'] ?? false),
            title: $text($d['title'] ?? null),
            description: $text($d['description'] ?? null),
            images: array_values(array_filter(array_map(fn (array $i): ?array => ($url = self::safeUrl($i['url'] ?? null)) === null ? null : [
                'url' => $url, 'url_thumb' => self::safeUrl($i['url_thumb'] ?? null), 'is_main' => (bool) ($i['is_main'] ?? false),
            ], $d['images'] ?? []))),
            amenities: array_values(array_filter(array_map(function (array $a): ?array {
                $slug = is_string($a['slug'] ?? null) ? $a['slug'] : '';
                if ($slug === '') {
                    return null;
                }

                return ['slug' => $slug, 'title' => (string) ($a['title'] ?? $slug)];
            }, $d['amenities'] ?? []))),
            subwayStations: array_values(array_map(
                fn (array $s): string => trim(($s['title'] ?? '').(isset($s['walk_minutes']) ? " ({$s['walk_minutes']} ".__('gshome.listings.minutes').')' : '')),
                $d['subway_stations'] ?? [],
            )),
            sellerCategory: self::category($d['seller'] ?? []),
            agencyName: $d['seller']['agency_name'] ?? null,
            contactName: $d['contact']['name'] ?? null,
            contactPhone: $phone,
            contactPhoneE164: array_key_exists('phone_e164', $d['contact'] ?? [])
                ? (is_string($d['contact']['phone_e164']) ? $d['contact']['phone_e164'] : null)
                : PhoneNumber::tryNormalize($phone),
            phoneFoundE164: self::text($d['contact']['phone_found_e164'] ?? null),
            districtId: isset($d['district']['id']) ? (int) $d['district']['id'] : null,
            publishedAt: $dates['publishedAt'],
            bumpedAt: $dates['bumpedAt'],
            firstSeenAt: $dates['firstSeenAt'],
            olderDuplicateAt: $dates['olderDuplicateAt'],
            sortAt: $dates['sortAt'],
            cardSeenAt: $dates['cardSeenAt'],
            hasViber: (bool) ($d['contact']['has_viber'] ?? false),
            hasWhatsapp: (bool) ($d['contact']['has_whatsapp'] ?? false),
            clusterId: isset($cluster['id']) ? (int) $cluster['id'] : null,
            clusterListingsCount: (int) ($cluster['listings_count'] ?? 1),
            clusterPhonesE164: array_values(array_filter(is_array($cluster['phones_e164'] ?? null) ? $cluster['phones_e164'] : [], 'is_string')),
            clusterListings: array_values(array_map(fn (array $m): array => [
                'id' => (int) $m['id'],
                'source' => (string) $m['source'],
                'source_url' => self::safeUrl($m['source_url'] ?? null),
                'seller_category' => self::category($m['seller'] ?? []),
                'agency_name' => $m['seller']['agency_name'] ?? null,
                'contact_name' => $m['contact']['name'] ?? null,
                'phone_e164' => is_string($m['contact']['phone_e164'] ?? null) ? $m['contact']['phone_e164'] : null,
                'price_usd' => isset($m['price']['usd']) ? (float) $m['price']['usd'] : null,
                'match' => self::match($m['match'] ?? null),
            ], $cluster['listings'] ?? [])),
            sourceCreatedAt: isset($d['source_created_at']) ? Carbon::parse($d['source_created_at']) : null,
            partial: (bool) ($d['partial'] ?? false),
            refreshable: (bool) ($d['refreshable'] ?? false),
            match: self::match($d['match'] ?? null),
            subdistrictId: isset($d['subdistrict']['id']) ? (int) $d['subdistrict']['id'] : null,
            conditionSlug: self::text($d['condition_slug'] ?? null),
            buildingStatusSlug: self::text($d['building_status_slug'] ?? null),
            commercialTypeSlug: self::text($d['commercial_type_slug'] ?? null),
            propertyTypeSlug: self::text($d['property_type']['slug'] ?? null),
            externalId: is_int($d['external_id'] ?? null) ? (string) $d['external_id'] : self::text($d['external_id'] ?? null),
            cityId: isset($d['city']['id']) ? (int) $d['city']['id'] : null,
        );
    }

    private static function whole(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    private static function decimal(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /** В href/src пускаем только http(s): javascript: и data: из API отбрасываем. */
    /** Номер объявления из ссылки myhome.ge (/pr/номер/) или ss.ge (…-номер): у копий в группе API отдаёт только ссылку. */
    public static function numberFromUrl(?string $url): ?string
    {
        $path = $url === null ? null : parse_url($url, PHP_URL_PATH);

        return is_string($path) && preg_match('~/pr/(\d+)(?:/|$)|(?:-|/)(\d{6,})/?$~', $path, $m) === 1 ? ($m[2] ?? $m[1]) : null;
    }

    private static function safeUrl(mixed $url): ?string
    {
        if (! is_string($url)) {
            return null;
        }
        $scheme = parse_url(trim($url), PHP_URL_SCHEME);

        return is_string($scheme) && in_array(strtolower($scheme), ['http', 'https'], true) ? trim($url) : null;
    }

    /** @param  array<string, mixed>  $seller */
    private static function category(array $seller): SellerCategory
    {
        return match (true) {
            (bool) ($seller['is_owner'] ?? false) => SellerCategory::Owner,
            (bool) ($seller['is_agency'] ?? false) || filled($seller['agency_name'] ?? null) => SellerCategory::Agency,
            default => SellerCategory::Agent,
        };
    }

    /**
     * Кто выложил объявление на площадке: собственник, название агентства или агент.
     * Название агентства важнее слова «агентство».
     */
    public static function postedBy(SellerCategory $category, ?string $agencyName): string
    {
        return $category === SellerCategory::Agency && filled($agencyName)
            ? $agencyName
            : $category->getLabel();
    }

    public function posterLabel(): string
    {
        return self::postedBy($this->sellerCategory, $this->agencyName);
    }

    /** Номер для звонка: полный с карточки, иначе найденный вместо маски. Маска не набирается. */
    public function dialPhone(): ?string
    {
        return $this->contactPhoneE164 ?? $this->phoneFoundE164;
    }

    public function direction(): ?Direction
    {
        return Direction::tryFrom((string) $this->dealTypeSlug);
    }

    /** Цена для экрана в валюте, выбранной сотрудником, с пересчётом по курсу НБГ (решение 17.12.2026). */
    public function price(User $viewer): PriceView
    {
        return PriceView::make($this->priceUsd, $this->priceGel, $this->direction() === Direction::Rent, $viewer->price_currency ?? 'USD', app(NbgRates::class)->today());
    }

    /** Выложил собственник — это объявление или его копия в группе дублей. */
    public function fromOwner(): bool
    {
        return $this->sellerCategory === SellerCategory::Owner
            || in_array(SellerCategory::Owner, array_column($this->clusterListings, 'seller_category'), true);
    }

    /**
     * Миниатюры для листания в плитке, главная — первой.
     *
     * @return list<string>
     */
    public function thumbs(int $limit): array
    {
        $urls = array_map(fn (array $i): string => $i['url_thumb'] ?? $i['url'], $this->images);

        return array_slice(array_values(array_unique(array_filter([$this->mainThumb(), ...$urls]))), 0, $limit);
    }

    public function mainThumb(): ?string
    {
        $main = collect($this->images)->firstWhere('is_main', true) ?? ($this->images[0] ?? null);

        return $main === null ? null : ($main['url_thumb'] ?? $main['url']);
    }

    public function facts(): string
    {
        return collect([
            $this->rooms === 0 ? __('gshome.listings.facts_short.studio') : ($this->rooms !== null ? trans_choice('gshome.listings.facts_short.rooms', $this->rooms) : null),
            $this->areaTotal !== null ? __('gshome.listings.facts_short.area', ['value' => rtrim(rtrim(number_format($this->areaTotal, 1, '.', ' '), '0'), '.')]) : null,
            $this->floor !== null ? __('gshome.listings.facts_short.floor', ['floor' => $this->floor.($this->floorsTotal ? "/{$this->floorsTotal}" : '')]) : null,
            $this->propertyType,
        ])->filter()->implode(' · ');
    }
}
