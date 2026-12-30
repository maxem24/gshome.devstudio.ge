<?php

namespace App\Portals\MyHome;

use App\Portals\DefaultExtras;
use App\Portals\Exceptions\PortalRejected;
use App\Portals\ListingDraft;
use App\Portals\Portal;
use App\Portals\PortalListing;
use App\Portals\PortalTables;
use App\Portals\PublishRequirements;
use Illuminate\Support\Facades\Log;

/**
 * ListingDraft → поля формы create (multipart) и полный JSON-объект PUT update.
 * Значение без известного id пропускается, а не угадывается (таблицы — из Real Estate, PortalTables).
 * street_id / urban_id / location_id / district_id сюда не попадают: в черновике нет id портала,
 * только id Real Estate; их подставит LocationResolver, когда он начнёт отдавать id в черновик.
 */
class MyHomeMapper
{
    /** 57 ключей тела PUT update (снято из браузера, docs/GSHome/14). Сервер ждёт все. */
    public const UPDATE_KEYS = [
        'real_estate_type_id', 'deal_type_id', 'rent_period', 'rent_type_id', 'city_id', 'street_id',
        'location_id', 'district_id', 'urban_id', 'metro_station_id', 'rs_code', 'appear_rs_code',
        'longitude', 'latitude', 'duration_id', 'parameters', 'status_id', 'build_year_id',
        'project_type_id', 'room_type_id', 'bedroom_type_id', 'bathroom_type_id', 'floor', 'total_floors',
        'height', 'balconies', 'balcony_area', 'heating_type_id', 'parking_type_id', 'hot_water_type_id',
        'material_type_id', 'condition_id', 'living_room_area', 'loggia_area', 'porch_area',
        'waiting_space_area', 'storeroom_area', 'living_room_type_id', 'storeroom_type_id',
        'door_window_type_id', 'area', 'area_type_id', 'price_type_id', 'total_price', 'square_price',
        'currency_id', 'phone_number', 'is_phone_number_visible', 'youtube_link', '3d_url',
        'ka', 'en', 'ru', 'images', 'hidden_owner_name', 'hidden_owner_phone_number', 'hidden_owner_comment',
    ];

    private const LANGS = ['ka', 'en', 'ru'];

    /**
     * Проверка до любого запроса: тип, у которого есть id на портале (таблица property_types из Real Estate); без сделки и без номера объявление не создать.
     *
     * @throws PortalRejected
     */
    public function assertPublishable(ListingDraft $draft): void
    {
        $portal = ['portal' => 'MyHome'];
        if (PortalTables::id('myhome', 'cities', $draft->city === '' ? null : $draft->city) === null) {
            throw PortalRejected::because('gshome.portals.errors.city_unmapped', $portal);
        }
        if (PortalTables::id('myhome', 'property_types', $draft->propertyType === '' ? null : $draft->propertyType) === null) {
            throw PortalRejected::because('gshome.portals.errors.type_unsupported', $portal);
        }
        if (PortalTables::id('myhome', 'deal_types', $draft->dealType === '' ? null : $draft->dealType) === null) {
            throw PortalRejected::because('gshome.portals.errors.deal_unsupported', $portal);
        }
        if ($draft->contactPhone === '') {
            throw PortalRejected::because('gshome.portals.errors.no_agent_phone', $portal);
        }
    }

    /**
     * Поля, без которых statements/create отвечает 422 (снято вживую 30.11 и 21.12.2026): координаты, состояние и
     * status_id — у коммерции вид помещения, у остальных типов статус здания.
     * Черновик их не требует, поэтому проверка — только перед публикацией.
     *
     * @return list<string> ключи полей gshome.portals.errors.field.*; пусто — публиковать можно
     */
    public function missingForPublish(ListingDraft $draft): array
    {
        $draft = DefaultExtras::apply($draft);
        $missing = [];
        if ($draft->lat === null || $draft->lng === null) {
            $missing[] = 'coordinates';
        }
        if (PortalTables::id('myhome', 'conditions', $draft->condition) === null) {
            $missing[] = 'condition';
        }
        if ($this->statusId($draft) === null) {
            $missing[] = $draft->propertyType === 'commercial' ? 'commercial_type' : 'building_status';
        }
        if (in_array($draft->propertyType, ['house', 'dacha'], true) && ($draft->areaTotal === null || $draft->areaTotal <= 0)) {
            $missing[] = 'house_area';
        }

        return $missing;
    }

    /** @throws PortalRejected */
    public function assertCompleteForPublish(ListingDraft $draft): void
    {
        PublishRequirements::assertOpen(Portal::MyHome, $draft);
        $missing = $this->missingForPublish($draft);
        if ($missing !== []) {
            throw PortalRejected::because('gshome.portals.errors.missing_fields', ['portal' => 'MyHome', 'fields' => $missing]);
        }
    }

    /**
     * @param  list<array{image_id: int|string, url: string}>  $images  результат upload-image
     * @return array<string, string> плоские поля multipart: `ka[comment]`, `images[0][url]` и т. д.
     *
     * @throws PortalRejected
     */
    public function toFormFields(ListingDraft $draft, array $images): array
    {
        $this->assertPublishable($draft);
        $fields = $this->createDefaults() + $this->fields($draft);
        // Спальни — всегда явно: сайт сбрасывает их при смене комнат.
        $fields['bedroom_type_id'] = $draft->bedrooms;
        $fields['websites'] = [2];
        $extras = DefaultExtras::myHomeParameters($draft);
        if ($extras !== []) {
            $fields['parameters'] = $extras;
        }
        $fields['images'] = $images;

        $flat = [];
        $this->flatten($fields, '', $flat);

        return $flat;
    }

    /**
     * Полное тело PUT: текущее состояние объявления (`data.statement` из edit) + наши изменения.
     *
     * @param  array<string, mixed>  $statement
     * @return array<string, mixed> ровно UPDATE_KEYS
     *
     * @throws PortalRejected
     */
    public function toUpdateBody(array $statement, ListingDraft $draft): array
    {
        $this->assertPublishable($draft);
        $changes = $this->fields($draft);
        $changes['bedroom_type_id'] = $draft->bedrooms; // null тоже уходит явно

        $body = [];
        foreach (self::UPDATE_KEYS as $key) {
            $body[$key] = $statement[$key] ?? null;
        }
        foreach ($changes as $key => $value) {
            if (in_array($key, self::LANGS, true)) {
                $current = is_array($body[$key]) ? $body[$key] : [];
                $body[$key] = array_replace($current, $value);
            } elseif (array_key_exists($key, $body) && ($value !== null || $key === 'bedroom_type_id')) {
                $body[$key] = $value;
            }
        }
        // Служебные поля, которых у объявления нет, берут значения по умолчанию; существующие не трогаем.
        $defaults = $this->createDefaults();
        foreach (['duration_id', 'project_type_id', 'area_type_id', 'price_type_id'] as $key) {
            $body[$key] ??= $defaults[$key];
        }
        // Опции по умолчанию — к тем, что уже отмечены на портале; снятая галочка с портала ничего не убирает.
        $extras = DefaultExtras::myHomeParameters($draft);
        if ($extras !== []) {
            $current = is_array($body['parameters']) ? array_map(intval(...), array_filter($body['parameters'], is_numeric(...))) : [];
            $body['parameters'] = array_values(array_unique([...$current, ...$extras]));
        }
        // Фото при правке не трогаем: остаются те, что уже на портале.
        $body['images'] = is_array($statement['images'] ?? null) ? $statement['images'] : [];

        return $body;
    }

    /**
     * data.statement из GET edit/{uuid} → поля ListingDraft. Поле, которого нет в ответе, пропускается.
     * Номер и статус — из записи списка кабинета ($cabinet): в edit их нет.
     *
     * @param  array<string, mixed>  $statement
     * @param  array<string, mixed>|null  $cabinet
     */
    public function fromStatement(array $statement, ?array $cabinet = null): PortalListing
    {
        $fields = [];
        $price = $this->number($statement['total_price'] ?? null);
        $currency = PortalTables::slug('myhome', 'currencies', $statement['currency_id'] ?? null);
        // Цена без известной валюты (GEL/USD) не берётся: иначе её можно принять как лари.
        if ($price !== null && ($currency === 'GEL' || $currency === 'USD')) {
            $fields[$currency === 'USD' ? 'priceUsd' : 'priceGel'] = $price;
            $fields['currency'] = $currency;
        }
        $ka = $statement['ka'] ?? null;
        if (is_array($ka) && is_string($ka['comment'] ?? null)) {
            $fields['description'] = $ka['comment'];
        }
        foreach (['rooms' => 'room_type_id', 'bedrooms' => 'bedroom_type_id', 'floor' => 'floor', 'floorsTotal' => 'total_floors'] as $name => $key) {
            $value = $this->number($statement[$key] ?? null);
            if ($value !== null) {
                $fields[$name] = (int) $value;
            }
        }
        $area = $this->number($statement['area'] ?? null);
        if ($area !== null) {
            $fields['areaTotal'] = $area;
        }

        $number = $this->numberFrom($cabinet ?? []);

        return new PortalListing(
            $this->statusFrom($statement, $cabinet),
            $fields,
            is_array($statement['images'] ?? null) ? count($statement['images']) : 0,
            $number,
            $number === null ? null : $this->publicUrl($number),
        );
    }

    /**
     * Числовой id объявления из записи списка кабинета (`id`, снято 30.11.2026).
     *
     * @param  array<string, mixed>  $entry
     */
    public function numberFrom(array $entry): ?string
    {
        $id = $entry['id'] ?? null;

        return is_int($id) || (is_string($id) && ctype_digit($id)) ? (string) $id : null;
    }

    public function publicUrl(string $number): string
    {
        return "https://www.myhome.ge/pr/{$number}/";
    }

    /**
     * Состояние на портале. Есть запись кабинета — по её статусу на сайте MyHome (`website_status_id_by_website["2"]`,
     * справочник users/statements/statuses, снято 30.11.2026): 2 текущее и 6 истекает → active, 3 не оплачено → unpaid,
     * 8 черновик → draft, 5 заблокировано, 7 истекло, 9 выключено → removed, другой код → moderation (и в лог).
     * Записи нет — по edit: `deleted_at` → removed,
     * иначе active (прежнее предположение, _ASSUMED.md).
     *
     * @param  array<string, mixed>  $statement
     * @param  array<string, mixed>|null  $cabinet
     */
    private function statusFrom(array $statement, ?array $cabinet = null): string
    {
        $site = is_array($cabinet['website_status_id_by_website'] ?? null) ? ($cabinet['website_status_id_by_website']['2'] ?? null) : null;
        if (is_array($site) && is_int($site['status_id'] ?? null)) {
            return match ($site['status_id']) {
                2, 6 => 'active',
                3 => 'unpaid',
                8 => 'draft',
                5, 7, 9 => 'removed',
                // Новый код MyHome: не снимаем (removed освободил бы место и необратим из карточки), а показываем
                // предупреждение «на модерации» и пишем код в лог, чтобы добавить его в таблицу.
                default => $this->unknownCabinetStatus($site['status_id']),
            };
        }
        if (! empty($statement['deleted_at'])) {
            return 'removed';
        }

        return ($statement['is_active'] ?? true) === false ? 'moderation' : 'active';
    }

    private function unknownCabinetStatus(int $code): string
    {
        Log::warning("MyHome: неизвестный код статуса в кабинете ({$code}) — показываем как «на модерации».");

        return 'moderation';
    }

    private function number(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }

    /**
     * Значения, которые нужны только новому объявлению. При правке их нельзя накладывать на живое
     * состояние: там агент мог задать YouTube, 3D-тур, RS-код, скрыть телефон.
     *
     * @return array<string, mixed>
     */
    private function createDefaults(): array
    {
        return [
            'project_type_id' => 8, // «нестандартный»: единственное значение из документа 14
            'duration_id' => 1,
            'rs_code' => '',
            'appear_rs_code' => false,
            'area_type_id' => 1,
            'price_type_id' => 3,
            'is_phone_number_visible' => true,
            'youtube_link' => '',
            '3d_url' => '',
        ];
    }

    /** @return array<string, mixed> типизированные значения без null (кроме вложенных переводов) */
    private function fields(ListingDraft $d): array
    {
        $d = DefaultExtras::apply($d);
        $price = $d->currency === 'USD' ? $d->priceUsd : $d->priceGel;
        $fields = [
            'real_estate_type_id' => PortalTables::id('myhome', 'property_types', $d->propertyType),
            'deal_type_id' => PortalTables::id('myhome', 'deal_types', $d->dealType === '' ? null : $d->dealType),
            'city_id' => PortalTables::id('myhome', 'cities', $d->city === '' ? null : $d->city),
            'status_id' => $this->statusId($d),
            'condition_id' => PortalTables::id('myhome', 'conditions', $d->condition),
            'currency_id' => PortalTables::id('myhome', 'currencies', $d->currency),
            'longitude' => $d->lng,
            'latitude' => $d->lat,
            'room_type_id' => $d->rooms,
            'floor' => $d->floor,
            'total_floors' => $d->floorsTotal,
            'area' => $d->areaTotal,
            // Площадь участка дома: имя поля как в фильтре поиска MyHome (yard_area_from/to), предположение (_ASSUMED.md).
            'yard_area' => in_array($d->propertyType, ['house', 'dacha'], true) ? $d->yardArea : null,
            // Продажа: «возможен обмен» обязателен (422 can_exchanged при deal_type_id 1, снято 30.11.2026). Обмен не предлагаем.
            'can_exchanged' => $d->dealType === 'sale' ? false : null,
            'total_price' => $price,
            'square_price' => $price !== null && $d->areaTotal ? round($price / $d->areaTotal, 2) : null,
            'phone_number' => $d->contactPhone,
        ];
        $fields = array_filter($fields, fn ($v) => $v !== null);

        foreach (self::LANGS as $lang) {
            $texts = ['owner_name' => $d->contactName];
            if ($lang === 'ka') {
                $texts['comment'] = $d->description;
            }
            $address = self::addressText($d->district, $d->street);
            if ($address !== null) {
                $texts['address'] = $address;
            }
            if ($d->streetNumber !== null && $d->streetNumber !== '') {
                $texts['street_number'] = $d->streetNumber;
            }
            $fields[$lang] = $texts;
        }

        return $fields;
    }

    /** Одно поле MyHome на два смысла: у коммерции — вид помещения, у остальных — статус здания. */
    private function statusId(ListingDraft $d): ?int
    {
        return $d->propertyType === 'commercial'
            ? PortalTables::id('myhome', 'commercial_types', $d->commercialType)
            : PortalTables::id('myhome', 'building_statuses', $d->buildingStatus);
    }

    /** Адрес текстом для MyHome: «район, улица», если район выбран; иначе только улица. */
    private static function addressText(?string $district, ?string $street): ?string
    {
        $district = $district !== null && $district !== '' ? $district : null;
        $street = $street !== null && $street !== '' ? $street : null;
        if ($district !== null && $street !== null) {
            return $district.', '.$street;
        }

        return $district ?? $street;
    }

    /**
     * @param  array<mixed>  $data
     * @param  array<string, string>  $out
     */
    private function flatten(array $data, string $prefix, array &$out): void
    {
        foreach ($data as $key => $value) {
            $name = $prefix === '' ? (string) $key : "{$prefix}[{$key}]";
            if (is_array($value)) {
                $this->flatten($value, $name, $out);
            } elseif (is_bool($value)) {
                $out[$name] = $value ? '1' : '0';
            } else {
                $out[$name] = $value === null ? '' : (string) $value;
            }
        }
    }
}
