<?php

namespace App\Portals;

/**
 * Объявление, не привязанное к порталу: из него MyHomeMapper и SsGeMapper собирают тела запросов.
 * Контакт здесь всегда агента GS Home, никогда не собственника (см. DraftBuilder).
 */
final readonly class ListingDraft
{
    /**
     * @param  string  $dealType  'sale' | 'rent'; '' — Real Estate не знает сделку или она не продажа/аренда
     * @param  string  $propertyType  slug Real Estate: 'apartment' | 'house' | 'commercial' | 'land' | 'dacha' | 'hotel'; '' — неизвестен
     * @param  string  $city  slug города для таблиц порталов (из справочника cities Real Estate по id города, 'tbilisi'); '' — город не сопоставлен
     * @param  ?string  $subdistrict  id микрорайона в Real Estate (строкой); id портала подбирает маппер
     * @param  string  $currency  'GEL' | 'USD'
     * @param  string  $description  уже очищено от номеров
     * @param  list<string>  $photoUrls  полные адреса фото, главное первым, без превью
     * @param  list<string>  $agentEdited  поля места, изменённые агентом в окне
     * @param  list<string>  $amenitySlugs  slug удобств Real Estate
     * @param  string  $contactPhone  9 цифр без +995; '' — у агента нет номера
     */
    public function __construct(
        public string $dealType,
        public string $propertyType,
        public string $city, public ?string $district, public ?string $subdistrict,
        public ?string $street, public ?string $streetNumber, public ?float $lat, public ?float $lng,
        public ?float $areaTotal, public ?int $rooms, public ?int $bedrooms,
        public ?int $floor, public ?int $floorsTotal,
        public ?string $condition, public ?string $buildingStatus,
        public ?float $priceGel, public ?float $priceUsd, public string $currency,
        public string $description,
        public array $photoUrls, public array $amenitySlugs,
        public string $contactName, public string $contactPhone,
        public ?float $yardArea = null, // площадь участка, м² (дом, дача); у квартиры null
        // Поля места/состояния/площадей (DraftBuilder::PLACE_FIELDS), которые агент сам изменил в окне.
        // Только они переживают пересборку из Real Estate; остальное берётся свежим с сайта.
        public array $agentEdited = [],
        public ?string $commercialType = null, // вид помещения (slug commercial-types); только у коммерции
        // Галочка «дополнительная информация по умолчанию» (DefaultExtras); null — окно о ней ещё не спрашивало.
        public ?bool $defaultExtras = null,
    ) {}

    /**
     * Наша копия из portal_publications.payload (её пишет toArray() через Secrets::scrub).
     * Числа приводятся явно: jsonb может вернуть 75 вместо 75.0; null остаётся null.
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $string = fn (string $key): string => is_scalar($data[$key] ?? null) ? (string) $data[$key] : '';
        $nullableString = fn (string $key): ?string => is_scalar($data[$key] ?? null) ? (string) $data[$key] : null;
        $float = fn (string $key): ?float => is_numeric($data[$key] ?? null) ? (float) $data[$key] : null;
        $int = fn (string $key): ?int => is_numeric($data[$key] ?? null) ? (int) $data[$key] : null;
        $list = fn (string $key): array => is_array($data[$key] ?? null)
            ? array_values(array_map(strval(...), array_filter($data[$key], is_scalar(...))))
            : [];

        return new self(
            dealType: $string('dealType'),
            propertyType: $string('propertyType'),
            city: $string('city'), district: $nullableString('district'), subdistrict: $nullableString('subdistrict'),
            street: $nullableString('street'), streetNumber: $nullableString('streetNumber'), lat: $float('lat'), lng: $float('lng'),
            areaTotal: $float('areaTotal'), rooms: $int('rooms'), bedrooms: $int('bedrooms'),
            floor: $int('floor'), floorsTotal: $int('floorsTotal'),
            condition: $nullableString('condition'), buildingStatus: $nullableString('buildingStatus'),
            priceGel: $float('priceGel'), priceUsd: $float('priceUsd'), currency: $string('currency'),
            description: $string('description'),
            photoUrls: $list('photoUrls'), amenitySlugs: $list('amenitySlugs'),
            contactName: $string('contactName'), contactPhone: $string('contactPhone'),
            yardArea: $float('yardArea'),
            agentEdited: $list('agentEdited'),
            commercialType: $nullableString('commercialType'),
            defaultExtras: is_bool($data['defaultExtras'] ?? null) ? $data['defaultExtras'] : null,
        );
    }

    /** @return array<string, mixed> для payload; секретов здесь нет, но payload всё равно проходит Secrets::scrub */
    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
