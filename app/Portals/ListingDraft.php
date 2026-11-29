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
     * @param  string  $city  slug города для таблиц порталов (`PortalTables::citySlug`, 'tbilisi'); '' — город не сопоставлен
     * @param  ?string  $subdistrict  id микрорайона в Real Estate (строкой); id портала подбирает маппер
     * @param  string  $currency  'GEL' | 'USD'
     * @param  string  $description  уже очищено от номеров
     * @param  list<string>  $photoUrls  полные адреса фото, главное первым, без превью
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
    ) {}
}
