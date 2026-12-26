<?php

namespace App\Portals;

use App\Models\User;
use App\RealEstate\Exceptions\RealEstateException;
use App\RealEstate\Listing;
use App\RealEstate\RealEstateClient;
use App\Support\PhoneNumber;

/** Real Estate → ListingDraft с контактом агента вместо собственника. */
final class DraftBuilder
{
    /** slug типов недвижимости Real Estate (`property_type.slug`); другое значение — '' (неизвестно). */
    private const PROPERTY_TYPES = ['apartment', 'house', 'commercial', 'land', 'dacha', 'hotel'];

    public function __construct(private readonly PortalAccounts $accounts = new PortalAccounts) {}

    /** Контакт — тот, кто публикует (`$agent`): его имя и личный номер, тот же, что подтверждён на портале. */
    public function build(Listing $listing, User $agent): ListingDraft
    {
        [$street, $streetNumber] = $this->street($listing->address, self::ownerPhones($listing));

        return new ListingDraft(
            dealType: in_array($listing->dealTypeSlug, ['sale', 'rent'], true) ? $listing->dealTypeSlug : '',
            // Что публикуемо, решают мапперы (по таблице типов портала); здесь тип только переносится.
            propertyType: in_array($listing->propertyTypeSlug, self::PROPERTY_TYPES, true) ? $listing->propertyTypeSlug : '',
            // Real Estate отдаёт у города id и название, таблицы порталов ждут slug: id → slug по справочнику.
            city: $this->citySlug($listing->cityId),
            district: $this->districtKa($listing),
            subdistrict: $listing->subdistrictId === null ? null : (string) $listing->subdistrictId,
            street: $street,
            streetNumber: $streetNumber,
            lat: $listing->lat,
            lng: $listing->lng,
            areaTotal: $listing->areaTotal,
            yardArea: in_array($listing->propertyTypeSlug, ['house', 'dacha'], true) ? $listing->yardArea : null,
            rooms: $listing->rooms,
            bedrooms: $listing->bedrooms,
            floor: $listing->floor,
            floorsTotal: $listing->floorsTotal,
            condition: $listing->conditionSlug,
            buildingStatus: $listing->buildingStatusSlug,
            commercialType: $listing->propertyTypeSlug === 'commercial' ? $listing->commercialTypeSlug : null,
            priceGel: $listing->priceGel,
            priceUsd: $listing->priceUsd,
            currency: 'GEL', // валюту берём лари, как на рынке
            description: PhoneScrubber::scrub(self::plainText((string) $listing->description), self::ownerPhones($listing)),
            photoUrls: $this->photos($listing),
            amenitySlugs: array_values(array_unique(array_column($listing->amenities, 'slug'))),
            contactName: $agent->name,
            contactPhone: $this->accounts->agentPhone($agent) ?? '',
        );
    }

    /**
     * Наша копия заново: основа — свежая сборка из Real Estate (адрес, площади, координаты, состояние — как сейчас),
     * поверх — только то, что агент правит в окне (AGENT_FIELDS из $ours). Одно правило для окна черновика
     * (прежняя строка) и для публикации после сбора полной информации. Контакт — $agent; строка с контактом
     * накладывает свой (Publications).
     *
     * @param  array<string, mixed>  $ours  payload нашей копии
     */
    public function rebuild(Listing $listing, User $agent, array $ours): ListingDraft
    {
        $edited = array_intersect_key($ours, array_flip(self::AGENT_FIELDS));
        // Адрес/точка/состояние/площади: в копии лежит вся первая сборка, поэтому «непусто» ещё не правка агента.
        // Держим только то, что он сам изменил в окне (agentEdited) и не стёр; остальное — свежее с сайта.
        $touched = is_array($ours['agentEdited'] ?? null) ? array_values(array_intersect(self::PLACE_FIELDS, $ours['agentEdited'])) : [];
        foreach (self::PLACE_FIELDS as $key) {
            if (! in_array($key, $touched, true) || ($edited[$key] ?? null) === null || $edited[$key] === '') {
                unset($edited[$key]);
            }
        }
        $edited['agentEdited'] = $touched;
        // После актуализации номера собственника могли стать известны (или смениться): описание агента чистим заново.
        if (is_string($edited['description'] ?? null)) {
            $edited['description'] = PhoneScrubber::scrub($edited['description'], self::ownerPhones($listing));
        }

        return ListingDraft::fromArray([...$this->build($listing, $agent)->toArray(), ...$edited]);
    }

    /**
     * Поля нашей копии, которые агент правит в окне. Цена, описание, фото и галочка доп. информации переживают пересборку всегда;
     * PLACE_FIELDS — только если агент их менял (ListingDraft::agentEdited).
     */
    public const AGENT_FIELDS = [
        'priceGel', 'priceUsd', 'currency', 'description', 'photoUrls', 'defaultExtras',
        ...self::PLACE_FIELDS,
    ];

    /** @var list<string> */
    public const PLACE_FIELDS = ['street', 'streetNumber', 'district', 'lat', 'lng', 'condition', 'buildingStatus', 'commercialType', 'areaTotal', 'yardArea'];

    /**
     * Район по-грузински из справочника (MyHome кладёт его в адрес на всех языках одной строкой, а окно хранит
     * то же значение). Нет id или справочник не ответил — название из объявления как есть.
     */
    private function districtKa(Listing $listing): ?string
    {
        if ($listing->districtId === null || $listing->cityId === null) {
            return $listing->district;
        }
        // Справочник не прочитался чем угодно — черновик всё равно собирается, с названием из объявления.
        $row = rescue(fn () => app(RealEstateClient::class)->dictionary('districts', ['city_id' => $listing->cityId])->firstWhere('id', $listing->districtId), null, report: false);

        return is_array($row) && is_string($row['title_ka'] ?? null) && $row['title_ka'] !== '' ? $row['title_ka'] : $listing->district;
    }

    /** slug города по id из справочника Real Estate; неизвестный город или сбой справочника — '' (город не сопоставлен). */
    private function citySlug(?int $cityId): string
    {
        if ($cityId === null) {
            return '';
        }
        try {
            $row = app(RealEstateClient::class)->dictionary('cities')->firstWhere('id', $cityId);
        } catch (RealEstateException) {
            return '';
        }

        return is_array($row) && is_string($row['slug'] ?? null) ? $row['slug'] : '';
    }

    /** Все номера собственника и его копий — их нельзя оставлять ни в одном тексте. @return list<string> */
    public static function ownerPhones(Listing $listing): array
    {
        $phones = [
            $listing->contactPhoneE164,
            PhoneNumber::tryNormalize($listing->contactPhone),
            ...$listing->clusterPhonesE164,
            ...array_column($listing->clusterListings, 'phone_e164'),
        ];

        return array_values(array_unique(array_filter($phones, is_string(...))));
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

    /** Описание из Real Estate приходит с HTML (<br />, &amp;): порталы показывают его как текст, поэтому — в обычный текст. */
    public static function plainText(string $html): string
    {
        $text = preg_replace('~<br\s*/?>~i', "\n", $html) ?? $html;
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("~[ \t]*\n[ \t]*~", "\n", $text) ?? $text;

        return trim(preg_replace("~\n{3,}~", "\n\n", $text) ?? $text);
    }
}
