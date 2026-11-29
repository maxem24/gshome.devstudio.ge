<?php

namespace App\Portals\SsGe;

use App\Portals\Exceptions\PortalRejected;
use App\Portals\ListingDraft;
use App\Portals\PortalTables;

/**
 * ListingDraft → плоские тела create-draft / create-application / create-edit-application.
 * Значение без известного id пропускается, а не угадывается (таблицы — config/portals/ssge.php).
 * subdistrictId / streetId сюда не попадают: в черновике id микрорайона — из Real Estate, а не из ss.ge.
 */
class SsGeMapper
{
    /**
     * Проверка до любого запроса: без сделки с известным id и без номера объявление не создать.
     * Продажа сюда не проходит, пока id продажи на ss.ge не снят (docs/GSHome/15).
     *
     * @throws PortalRejected
     */
    public function assertPublishable(ListingDraft $draft): void
    {
        if (PortalTables::id('ssge', 'deal_types', $draft->dealType === '' ? null : $draft->dealType) === null) {
            throw new PortalRejected('ss.ge: тип сделки не определён или у него нет id на ss.ge (id продажи не снят).');
        }
        if ($draft->contactPhone === '') {
            throw new PortalRejected('ss.ge: у агента нет номера телефона для объявления.');
        }
    }

    /**
     * Тело create-draft (`realEstateApplicationId: 0` — новый черновик).
     *
     * @return array<string, mixed>
     *
     * @throws PortalRejected
     */
    public function toDraftBody(ListingDraft $d): array
    {
        $this->assertPublishable($d);

        // Валюта объявления: своя, если id известен, иначе лари.
        $currency = PortalTables::id('ssge', 'currencies', $d->currency) !== null ? $d->currency : 'GEL';
        $currencyId = PortalTables::id('ssge', 'currencies', $currency);
        $price = $currency === 'USD' ? $d->priceUsd : $d->priceGel;
        $unit = fn (?float $total) => $total !== null && $d->areaTotal ? round($total / $d->areaTotal, 2) : null;

        $body = array_filter([
            'realEstateTypeId' => PortalTables::id('ssge', 'property_types', $d->propertyType),
            'realEstateDealTypeId' => PortalTables::id('ssge', 'deal_types', $d->dealType),
            'cityId' => PortalTables::id('ssge', 'cities', $d->city),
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
            'floor' => $d->floor,
            'floors' => $d->floorsTotal,
            'status' => PortalTables::id('ssge', 'building_statuses', $d->buildingStatus),
            'state' => PortalTables::id('ssge', 'conditions', $d->condition),
        ], fn ($v) => $v !== null);

        $body['phoneNumbers'] = [[
            'hasViber' => false, 'hasWhatsapp' => false, 'isApproved' => true, 'isMain' => false,
            'phoneNumber' => $d->contactPhone,
        ]];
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
    public function toApplicationBody(ListingDraft $d, int $applicationId, array $images): array
    {
        return array_replace($this->toDraftBody($d), [
            'images' => $images,
            'realEstateApplicationId' => $applicationId,
            'userType' => 'Broker',
        ]);
    }

    private const IMAGE_KEYS = ['applicationImageId', 'fileName', 'isMain', 'is360', 'orderNo', 'imageRotation'];

    /**
     * Тело create-edit-application: текущее состояние объявления (ответ get-edit-application) + поля из черновика.
     * Затираются только поля, которые есть в черновике; всё, что выставлено на портале (микрорайон, улица,
     * удобства, прочие телефоны, фото), сохраняется. Флаг `isEdit` обязателен: без него правка остаётся
     * «черновиком правки» и снимает объявление с выдачи (docs/GSHome/15).
     *
     * @param  array<string, mixed>  $current  ответ get-edit-application
     * @return array<string, mixed>
     *
     * @throws PortalRejected
     */
    public function toEditBody(ListingDraft $d, int $applicationId, array $current): array
    {
        $changes = $this->toDraftBody($d);
        unset($changes['moderationBlockCategories']); // null из черновика не должен затирать значение портала
        $phone = $changes['phoneNumbers'][0];
        $others = array_values(array_filter(
            is_array($current['phoneNumbers'] ?? null) ? $current['phoneNumbers'] : [],
            fn ($p) => is_array($p) && ($p['phoneNumber'] ?? null) !== $phone['phoneNumber'],
        ));
        $changes['phoneNumbers'] = [$phone, ...$others];

        $images = [];
        foreach (is_array($current['images'] ?? null) ? $current['images'] : [] as $image) {
            if (is_array($image) && isset($image['applicationImageId'], $image['fileName'])) {
                $images[] = array_intersect_key($image, array_flip(self::IMAGE_KEYS));
            }
        }

        return array_replace($current, $changes, [
            'images' => $images,
            'realEstateApplicationId' => $applicationId,
            'isEdit' => true,
        ]);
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
}
