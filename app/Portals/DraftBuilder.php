<?php

namespace App\Portals;

use App\Models\User;
use App\RealEstate\Listing;
use App\Support\PhoneNumber;
use InvalidArgumentException;

/** Real Estate → ListingDraft с контактом агента вместо собственника. */
final class DraftBuilder
{
    /** slug типов недвижимости Real Estate (`property_type.slug`); другое значение — '' (неизвестно). */
    private const PROPERTY_TYPES = ['apartment', 'house', 'commercial', 'land', 'dacha', 'hotel'];

    /**
     * @param  ?string  $phoneE164  номер агента из его `phones`; не задан — первый по id
     *
     * @throws InvalidArgumentException номер не из списка агента
     */
    public function build(Listing $listing, User $agent, ?string $phoneE164 = null): ListingDraft
    {
        [$street, $streetNumber] = $this->street($listing->address, $this->ownerPhones($listing));

        return new ListingDraft(
            dealType: in_array($listing->dealTypeSlug, ['sale', 'rent'], true) ? $listing->dealTypeSlug : '',
            // Что публикуемо, решают мапперы (пока только квартиры); здесь тип только переносится.
            propertyType: in_array($listing->propertyTypeSlug, self::PROPERTY_TYPES, true) ? $listing->propertyTypeSlug : '',
            // Real Estate отдаёт название города на языке запроса, таблицы порталов ждут slug.
            city: PortalTables::citySlug($listing->city) ?? '',
            district: $listing->district,
            subdistrict: $listing->subdistrictId === null ? null : (string) $listing->subdistrictId,
            street: $street,
            streetNumber: $streetNumber,
            lat: $listing->lat,
            lng: $listing->lng,
            areaTotal: $listing->areaTotal,
            rooms: $listing->rooms,
            bedrooms: $listing->bedrooms,
            floor: $listing->floor,
            floorsTotal: $listing->floorsTotal,
            condition: $listing->conditionSlug,
            buildingStatus: $listing->buildingStatusSlug,
            priceGel: $listing->priceGel,
            priceUsd: $listing->priceUsd,
            currency: 'GEL', // валюту берём лари, как на рынке
            description: PhoneScrubber::scrub((string) $listing->description, $this->ownerPhones($listing)),
            photoUrls: $this->photos($listing),
            amenitySlugs: array_values(array_unique(array_column($listing->amenities, 'slug'))),
            contactName: $agent->name,
            contactPhone: PhoneScrubber::nineDigits($this->agentPhone($agent, $phoneE164)),
        );
    }

    /** Все номера собственника и его копий — их нельзя оставлять ни в одном тексте. @return list<string> */
    private function ownerPhones(Listing $listing): array
    {
        $phones = [
            $listing->contactPhoneE164,
            PhoneNumber::tryNormalize($listing->contactPhone),
            ...$listing->clusterPhonesE164,
            ...array_column($listing->clusterListings, 'phone_e164'),
        ];

        return array_values(array_unique(array_filter($phones, is_string(...))));
    }

    private function agentPhone(User $agent, ?string $chosen): ?string
    {
        $own = $agent->phones()->orderBy('id')->pluck('number')
            ->map(fn (string $number): ?string => PhoneNumber::tryNormalize($number))
            ->filter()->values();

        if ($chosen === null) {
            return $own->first();
        }
        $chosen = PhoneNumber::tryNormalize($chosen);
        if ($chosen === null || ! $own->contains($chosen)) {
            throw new InvalidArgumentException('Номер не из списка номеров агента.');
        }

        return $chosen;
    }

    /**
     * Улица и номер дома из строки адреса: «ул. Чавчавадзе, 10» → [«ул. Чавчавадзе», «10»].
     * Номера не нашли — вся строка улица. Агент проверяет это в окне перед отправкой.
     *
     * @param  list<string>  $ownerPhones
     * @return array{0: ?string, 1: ?string}
     */
    private function street(?string $address, array $ownerPhones): array
    {
        $address = PhoneScrubber::scrub((string) $address, $ownerPhones);
        if ($address === '') {
            return [null, null];
        }
        if (preg_match('/^(.+?)[\s,]+(\d+[\p{L}\d\/\-]*)$/u', $address, $m) === 1) {
            return [rtrim($m[1], " ,\t"), $m[2]];
        }

        return [$address, null];
    }

    /** @return list<string> полные адреса, главное фото первым */
    private function photos(Listing $listing): array
    {
        $images = $listing->images;
        usort($images, fn (array $a, array $b): int => (int) $b['is_main'] <=> (int) $a['is_main']);

        return array_values(array_map(fn (array $i): string => $i['url'], $images));
    }
}
