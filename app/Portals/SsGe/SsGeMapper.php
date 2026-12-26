<?php

namespace App\Portals\SsGe;

use App\Portals\DefaultExtras;
use App\Portals\Exceptions\PortalRejected;
use App\Portals\ListingDraft;
use App\Portals\Portal;
use App\Portals\PortalTables;
use App\Portals\PublishRequirements;

/**
 * ListingDraft → плоские тела create-draft / create-application / create-edit-application.
 * Значение без известного id пропускается, а не угадывается (таблицы — из Real Estate, PortalTables).
 * subdistrictId / streetId сюда не попадают: в черновике id микрорайона — из Real Estate, а не из ss.ge.
 */
class SsGeMapper
{
    /**
     * Проверка до любого запроса: тип, у которого есть id на портале (таблица property_types из Real Estate); без сделки с известным id и без номера объявление не создать.
     *
     * @throws PortalRejected
     */
    public function assertPublishable(ListingDraft $draft): void
    {
        $portal = ['portal' => 'ss.ge'];
        if (PortalTables::id('ssge', 'cities', $draft->city === '' ? null : $draft->city) === null) {
            throw PortalRejected::because('gshome.portals.errors.city_unmapped', $portal);
        }
        if (PortalTables::id('ssge', 'property_types', $draft->propertyType === '' ? null : $draft->propertyType) === null) {
            throw PortalRejected::because('gshome.portals.errors.type_unsupported', $portal);
        }
        if (PortalTables::id('ssge', 'deal_types', $draft->dealType === '' ? null : $draft->dealType) === null) {
            throw PortalRejected::because('gshome.portals.errors.deal_unsupported', $portal);
        }
        if ($draft->contactPhone === '') {
            throw PortalRejected::because('gshome.portals.errors.no_agent_phone', $portal);
        }
    }

    /**
     * Поля, без которых публикация не выходит: дом и дача без площади дома и участка — ss.ge отвечает success,
     * но заявка остаётся черновиком (снято 30.11.2026). То же у коммерции без вида помещения и статуса здания
     * (заявка 37745873, 21.12.2026). Черновик их не требует.
     *
     * @return list<string> ключи полей gshome.portals.errors.field.*; пусто — публиковать можно
     */
    public function missingForPublish(ListingDraft $draft): array
    {
        $draft = DefaultExtras::apply($draft);
        $missing = [];
        if ($draft->propertyType === 'commercial') {
            if (PortalTables::id('ssge', 'commercial_types', $draft->commercialType) === null) {
                $missing[] = 'commercial_type';
            }
            if (PortalTables::id('ssge', 'building_statuses', $draft->buildingStatus) === null) {
                $missing[] = 'building_status';
            }
        }
        if (! $this->isHouse($draft)) {
            return $missing;
        }
        if ($draft->areaTotal === null || $draft->areaTotal <= 0) {
            $missing[] = 'house_area';
        }
        if ($draft->yardArea === null || $draft->yardArea <= 0) {
            $missing[] = 'yard_area';
        }

        return $missing;
    }

    /** @throws PortalRejected */
    public function assertCompleteForPublish(ListingDraft $draft): void
    {
        PublishRequirements::assertOpen(Portal::SsGe, $draft);
        $missing = $this->missingForPublish($draft);
        if ($missing !== []) {
            throw PortalRejected::because('gshome.portals.errors.missing_fields', ['portal' => 'ss.ge', 'fields' => $missing]);
        }
    }

    /**
     * Тело create-draft (`realEstateApplicationId: 0` — новый черновик).
     *
     * @param  ?int  $phoneId  `userApprovedPhoneNumberId` номера агента из approvedPhoneIds(); null — id не известен, поле не шлётся
     *                         (предположение: вживую в черновике phoneNumbers пришёл пустым, _ASSUMED.md)
     * @return array<string, mixed>
     *
     * @throws PortalRejected
     */
    public function toDraftBody(ListingDraft $d, ?int $phoneId = null): array
    {
        $this->assertPublishable($d);
        $d = DefaultExtras::apply($d);

        // Валюта объявления: своя, если id известен, иначе лари.
        $currency = PortalTables::id('ssge', 'currencies', $d->currency) !== null ? $d->currency : 'GEL';
        $currencyId = PortalTables::id('ssge', 'currencies', $currency);
        $price = $currency === 'USD' ? $d->priceUsd : $d->priceGel;
        $unit = fn (?float $total) => $total !== null && $d->areaTotal ? round($total / $d->areaTotal, 2) : null;

        $body = array_filter([
            'realEstateTypeId' => PortalTables::id('ssge', 'property_types', $d->propertyType),
            'realEstateDealTypeId' => PortalTables::id('ssge', 'deal_types', $d->dealType),
            'cityId' => PortalTables::id('ssge', 'cities', $d->city === '' ? null : $d->city),
            'currencyId' => $currencyId,
            'showSiteCurrencyId' => $currencyId,
            'priceType' => 1,
            'price' => $price,
            'priceUsd' => $d->priceUsd,
            'unitPrice' => $unit($price),
            'unitPriceUsd' => $unit($d->priceUsd),
            'locationLatitude' => $d->lat,
            'locationLongitude' => $d->lng,
            'streetNumber' => $d->streetNumber === '' ? null : $d->streetNumber,
            'rooms' => $d->rooms,
            'bedrooms' => $d->bedrooms,
            'totalArea' => $d->areaTotal,
            // Дом и дача: без площади дома и участка ss.ge отвечает success, но заявка остаётся черновиком (снято 30.11.2026).
            'areaOfHouse' => $this->isHouse($d) ? $d->areaTotal : null,
            'areaOfYard' => $this->isHouse($d) ? $d->yardArea : null,
            'floor' => $d->floor,
            'floors' => $d->floorsTotal,
            'status' => PortalTables::id('ssge', 'building_statuses', $d->buildingStatus),
            'commercialRealEstateType' => $d->propertyType === 'commercial' ? PortalTables::id('ssge', 'commercial_types', $d->commercialType) : null,
            'state' => PortalTables::id('ssge', 'conditions', $d->condition),
        ], fn ($v) => $v !== null);

        $body += DefaultExtras::ssGeFields($d);
        $body['phoneNumbers'] = [array_filter([
            'hasViber' => false, 'hasWhatsapp' => false, 'isApproved' => true, 'isMain' => true,
            'phoneNumber' => $d->contactPhone,
            'userApprovedPhoneNumberId' => $phoneId,
        ], fn ($v) => $v !== null)];
        $body['contactPerson'] = $d->contactName;
        $body['messagingOn'] = true;
        $body['phoneCallsOn'] = true;
        $body['descriptionGe'] = $d->description;
        $body['moderationBlockCategories'] = null;
        $body['realEstateApplicationId'] = 0;

        return $body;
    }

    /**
     * Тело `application` для create-application.
     *
     * @param  list<array<string, mixed>>  $images  из SsGeClient: applicationImageId, fileName, isMain, …
     * @return array<string, mixed>
     */
    public function toApplicationBody(ListingDraft $d, int $applicationId, array $images, ?int $phoneId = null): array
    {
        return array_replace($this->toDraftBody($d, $phoneId), [
            'images' => $images,
            'realEstateApplicationId' => $applicationId,
            'userType' => 'Broker',
        ]);
    }

    /**
     * Ключи ответа get-edit-application, которые можно переносить в тело правки: они есть в схеме create-draft,
     * имеют простой тип (int / string / bool) и черновик их не задаёт. Остальное из ответа (перечисления вроде
     * `toilet`, вложенные объекты, неизвестные ключи) отбрасывается: сырое тело сервер не принимает
     * (400, требует `model`; docs/GSHome/15). Список предположительный, пока не снята живая правка.
     */
    public const EDIT_KEEP = [
        'subdistrictId' => 'int', 'streetId' => 'int', 'streetNumber' => 'string', 'subway_station' => 'string',
        'park' => 'int', 'pharmacy' => 'int', 'school' => 'int', 'supermarket' => 'int',
        'airConditioning' => 'bool', 'balcony' => 'bool',
    ];

    /**
     * Тело create-edit-application в формате create-draft: поля черновика + перечисленные в EDIT_KEEP значения
     * портала, которых в черновике нет + прочие телефоны + фото в формате создания. Флаг `isEdit` обязателен:
     * без него правка остаётся «черновиком правки» и снимает объявление с выдачи (docs/GSHome/15).
     *
     * @param  array<string, mixed>  $current  ответ get-edit-application
     * @return array<string, mixed>
     *
     * @throws PortalRejected
     */
    public function toEditBody(ListingDraft $d, int $applicationId, array $current): array
    {
        $body = $this->toDraftBody($d);

        foreach (self::EDIT_KEEP as $key => $type) {
            $value = $current[$key] ?? null;
            $ok = match ($type) {
                'int' => is_int($value),
                'string' => is_string($value) && $value !== '',
                'bool' => is_bool($value),
            };
            if ($ok && ! array_key_exists($key, $body)) {
                $body[$key] = $value;
            }
        }

        $phone = $body['phoneNumbers'][0];
        $phone['isMain'] = false; // главным остаётся номер, выбранный на портале; наш — просто присутствует
        $others = [];
        foreach (is_array($current['phoneNumbers'] ?? null) ? $current['phoneNumbers'] : [] as $p) {
            if (is_array($p) && is_string($p['phoneNumber'] ?? null) && $p['phoneNumber'] !== '' && $p['phoneNumber'] !== $phone['phoneNumber']) {
                $others[] = [
                    'hasViber' => (bool) ($p['hasViber'] ?? false), 'hasWhatsapp' => (bool) ($p['hasWhatsapp'] ?? false),
                    'isApproved' => (bool) ($p['isApproved'] ?? true), 'isMain' => (bool) ($p['isMain'] ?? false),
                    'phoneNumber' => $p['phoneNumber'],
                ];
            }
        }
        $body['phoneNumbers'] = [$phone, ...$others];

        $images = [];
        foreach (is_array($current['images'] ?? null) ? $current['images'] : [] as $n => $image) {
            if (is_array($image) && is_int($image['applicationImageId'] ?? null) && is_string($image['fileName'] ?? null)) {
                $images[] = [
                    'applicationImageId' => $image['applicationImageId'], 'fileName' => $image['fileName'],
                    'isMain' => (bool) ($image['isMain'] ?? $n === 0), 'is360' => (bool) ($image['is360'] ?? false),
                    'orderNo' => (int) ($image['orderNo'] ?? $n), 'imageRotation' => (int) ($image['imageRotation'] ?? 0),
                ];
            }
        }
        $body['images'] = $images;
        $body['realEstateApplicationId'] = $applicationId;
        $body['isEdit'] = true;

        return $body;
    }

    /**
     * Описание фото для поля `images`.
     *
     * @return array{applicationImageId: int, fileName: string, isMain: bool, is360: bool, orderNo: int, imageRotation: int}
     */
    public function imageEntry(int $imageId, string $fileName, int $order): array
    {
        return [
            'applicationImageId' => $imageId, 'fileName' => $fileName,
            'isMain' => $order === 0, 'is360' => false, 'orderNo' => $order, 'imageRotation' => 0,
        ];
    }

    private function isHouse(ListingDraft $d): bool
    {
        return in_array($d->propertyType, ['house', 'dacha'], true);
    }
}
