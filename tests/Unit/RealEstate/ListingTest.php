<?php

namespace Tests\Unit\RealEstate;

use App\Enums\Direction;
use App\Enums\SellerCategory;
use App\RealEstate\Listing;
use Tests\Support\RealEstateFake;
use Tests\TestCase;

class ListingTest extends TestCase
{
    public function test_parses_core_fields(): void
    {
        $l = Listing::fromApi(RealEstateFake::listing(), 'ru');

        $this->assertSame(13, $l->id);
        $this->assertSame(Direction::Sale, $l->direction());
        $this->assertSame('Квартира в Ваке', $l->title);
        $this->assertSame('+995555123456', $l->contactPhoneE164);
        $this->assertSame(SellerCategory::Owner, $l->sellerCategory);
        $this->assertSame([], $l->clusterPhonesE164);
        $this->assertSame(1, $l->clusterListingsCount);
        $this->assertSame('https://re.test/storage/1_t.webp', $l->mainThumb());
    }

    public function test_condition_and_building_status_codes_are_read(): void
    {
        $l = Listing::fromApi(RealEstateFake::listing(['condition_slug' => 'white_frame', 'building_status_slug' => 'new_building']), 'ru');

        $this->assertSame('white_frame', $l->conditionSlug);
        $this->assertSame('new_building', $l->buildingStatusSlug);
        $this->assertNull(Listing::fromApi(RealEstateFake::listing(), 'ru')->conditionSlug);
    }

    public function test_property_type_slug_is_read(): void
    {
        $this->assertSame('apartment', Listing::fromApi(RealEstateFake::listing(), 'ru')->propertyTypeSlug);
        $this->assertSame('house', Listing::fromApi(RealEstateFake::listing(['property_type' => ['slug' => 'house', 'title' => 'Дом']]), 'ru')->propertyTypeSlug);
        $this->assertSame('Дом', Listing::fromApi(RealEstateFake::listing(['property_type' => ['slug' => 'house', 'title' => 'Дом']]), 'ru')->propertyType);
        $this->assertNull(Listing::fromApi(RealEstateFake::listing(['property_type' => null]), 'ru')->propertyTypeSlug);
    }

    public function test_partial_flag_defaults_to_false_and_is_read_from_api(): void
    {
        $this->assertFalse(Listing::fromApi(RealEstateFake::listing(), 'ru')->partial);
        $this->assertTrue(Listing::fromApi(RealEstateFake::listing(['partial' => true]), 'ru')->partial);
    }

    public function test_match_of_listing_and_cluster_copies(): void
    {
        $soft = ['type' => 'soft', 'confidence' => 70, 'missing' => ['rooms'], 'evidence' => ['price'], 'explanation' => 'Комнат нет у одной копии, совпала цена.'];
        $l = Listing::fromApi(RealEstateFake::listing([
            'match' => ['type' => 'full', 'confidence' => 100, 'missing' => [], 'evidence' => [], 'explanation' => null],
            'cluster' => ['id' => 5, 'match' => 'soft', 'min_confidence' => 70, 'listings_count' => 2, 'phones_e164' => [],
                'listings' => [['id' => 41, 'source' => 'myhome_ge', 'seller' => [], 'contact' => [], 'match' => $soft]]],
        ]), 'ru');

        $this->assertFalse($l->isSoftMatch());
        $this->assertSame(['type' => 'full', 'confidence' => 100, 'explanation' => null], $l->match);
        $this->assertSame(['type' => 'soft', 'confidence' => 70, 'explanation' => 'Комнат нет у одной копии, совпала цена.'], $l->clusterListings[0]['match']);
        $this->assertNull(Listing::fromApi(RealEstateFake::listing(), 'ru')->match);
    }

    public function test_title_falls_back_to_georgian(): void
    {
        $l = Listing::fromApi(RealEstateFake::listing(['title' => ['ru' => null], 'description' => ['ru' => null]]), 'ru');

        $this->assertSame('ბინა ვაკეში', $l->title);
        $this->assertSame('აღწერა', $l->description);
    }

    public function test_masked_phone_has_no_e164(): void
    {
        $l = Listing::fromApi(RealEstateFake::listing(['contact' => ['phone' => '555402***', 'phone_e164' => null]]), 'ru');

        $this->assertNull($l->contactPhoneE164);
        $this->assertNull($l->dialPhone());
    }

    public function test_found_phone_is_used_only_when_e164_is_missing(): void
    {
        $masked = Listing::fromApi(RealEstateFake::listing(['contact' => [
            'phone' => '555402***', 'phone_e164' => null, 'phone_found_e164' => '+995555402111',
        ]]), 'ru');
        $full = Listing::fromApi(RealEstateFake::listing(['contact' => [
            'phone' => '555123456', 'phone_e164' => '+995555123456', 'phone_found_e164' => '+995555999000',
        ]]), 'ru');
        $blank = Listing::fromApi(RealEstateFake::listing(['contact' => [
            'phone' => '555402***', 'phone_e164' => null, 'phone_found_e164' => '  ',
        ]]), 'ru');

        $this->assertSame('+995555402111', $masked->phoneFoundE164);
        $this->assertSame('+995555402111', $masked->dialPhone());
        $this->assertSame('+995555123456', $full->dialPhone());
        $this->assertNull($blank->phoneFoundE164);
    }

    public function test_old_api_without_e164_is_normalized_here(): void
    {
        $data = RealEstateFake::listing();
        unset($data['contact']['phone_e164']);

        $this->assertSame('+995555123456', Listing::fromApi($data, 'ru')->contactPhoneE164);
    }

    public function test_agency_name_without_flag_is_agency(): void
    {
        $l = Listing::fromApi(RealEstateFake::listing(['seller' => ['is_owner' => false, 'is_agency' => false, 'agency_name' => 'ელსერვისი']]), 'ru');

        $this->assertSame(SellerCategory::Agency, $l->sellerCategory);
    }

    public function test_poster_label_names_owner_agency_or_agent(): void
    {
        $owner = Listing::fromApi(RealEstateFake::listing(['seller' => ['is_owner' => true, 'is_agency' => false, 'agency_name' => 'Чужое агентство']]), 'ru');
        $agency = Listing::fromApi(RealEstateFake::listing(['seller' => ['is_owner' => false, 'is_agency' => true, 'agency_name' => 'Элсервис']]), 'ru');
        $agent = Listing::fromApi(RealEstateFake::listing(['seller' => ['is_owner' => false, 'is_agency' => false, 'agency_name' => null]]), 'ru');

        $this->assertSame('Собственник', $owner->posterLabel());
        $this->assertSame('Элсервис', $agency->posterLabel());
        $this->assertSame('Агент', $agent->posterLabel());
    }

    public function test_neither_owner_nor_agency_is_agent(): void
    {
        $l = Listing::fromApi(RealEstateFake::listing(['seller' => ['is_owner' => false, 'is_agency' => false, 'agency_name' => null]]), 'ru');

        $this->assertSame(SellerCategory::Agent, $l->sellerCategory);
    }

    public function test_cluster_phones_and_members(): void
    {
        $l = Listing::fromApi(RealEstateFake::listing(['cluster' => [
            'id' => 5, 'listings_count' => 2, 'phones_e164' => ['+995555123456', '+995555614795'],
            'listings' => [['id' => 55, 'source' => 'ss_ge', 'source_url' => 'https://x/55', 'is_primary' => false,
                'seller' => ['is_owner' => false, 'is_agency' => false, 'agency_name' => null],
                'contact' => ['name' => 'Агент', 'phone' => '555614795', 'phone_e164' => '+995555614795', 'has_viber' => false, 'has_whatsapp' => false],
                'price' => ['usd' => 89000.0, 'gel' => 240300.0], 'updated_at' => '2026-10-07T10:00:00+00:00']],
        ]]), 'ru');

        $this->assertSame(['+995555123456', '+995555614795'], $l->clusterPhonesE164);
        $this->assertSame(2, $l->clusterListingsCount);
        $this->assertSame(55, $l->clusterListings[0]['id']);
        $this->assertSame('+995555614795', $l->clusterListings[0]['phone_e164']);
    }

    public function test_cluster_id_is_read(): void
    {
        $this->assertNull(Listing::fromApi(RealEstateFake::listing(['cluster' => null]), 'ru')->clusterId);
        $this->assertSame(5, Listing::fromApi(RealEstateFake::listing(['cluster' => ['id' => 5, 'listings_count' => 1]]), 'ru')->clusterId);
    }

    public function test_non_http_urls_are_dropped(): void
    {
        $l = Listing::fromApi(RealEstateFake::listing([
            'source_url' => 'javascript:alert(1)',
            'images' => [['url' => 'javascript:alert(2)', 'url_thumb' => 'data:text/html,x', 'is_main' => true]],
            'cluster' => ['listings' => [['id' => 55, 'source' => 'ss_ge', 'source_url' => 'JavaScript:alert(3)']]],
        ]), 'ru');

        $this->assertNull($l->sourceUrl);
        $this->assertSame([], $l->images);
        $this->assertNull($l->clusterListings[0]['source_url']);
    }

    public function test_http_urls_stay_and_bad_thumb_becomes_null(): void
    {
        $l = Listing::fromApi(RealEstateFake::listing([
            'source_url' => 'https://home.ss.ge/13',
            'images' => [['url' => 'https://re.test/a.webp', 'url_thumb' => 'javascript:x', 'is_main' => true]],
        ]), 'ru');

        $this->assertSame('https://home.ss.ge/13', $l->sourceUrl);
        $this->assertSame('https://re.test/a.webp', $l->images[0]['url']);
        $this->assertNull($l->images[0]['url_thumb']);
    }

    public function test_studio_instead_of_zero_rooms(): void
    {
        $l = Listing::fromApi(RealEstateFake::listing(['rooms' => 0]), 'ru');

        $this->assertStringStartsWith('студия', $l->facts());
        $this->assertStringNotContainsString('0 комн.', $l->facts());
    }

    public function test_external_id_is_read(): void
    {
        $this->assertSame('13', Listing::fromApi(RealEstateFake::listing(), 'ru')->externalId);
        $this->assertSame('987', Listing::fromApi(RealEstateFake::listing(['external_id' => 987]), 'ru')->externalId);
        $this->assertNull(Listing::fromApi(RealEstateFake::listing(['external_id' => null]), 'ru')->externalId);
    }

    public function test_dates_from_real_estate_fields_in_tbilisi_time(): void
    {
        $l = Listing::fromApi(RealEstateFake::listing([
            'source' => 'myhome_ge',
            'published_at' => '2026-11-30T10:00:00+04:00',
            'bumped_at' => '2026-12-14T12:24:00+00:00',
            'first_seen_at' => '2026-12-01T09:00:00+04:00',
            'older_duplicate_at' => '2026-11-03T14:20:00+04:00',
        ]), 'ru');

        $this->assertSame('2026-11-30 10:00', $l->publishedAt?->format('Y-m-d H:i'));
        $this->assertSame('2026-12-14 16:24', $l->bumpedAt?->format('Y-m-d H:i'), 'UTC приводится к Тбилиси');
        $lines = $l->dateLines();
        $this->assertCount(3, $lines);
        $this->assertStringStartsWith('Создано: 30.11.2026', $lines[0]);
        $this->assertSame('Обновлено на портале: 14.12.2026 16:24', $lines[1]);
        $this->assertSame('Есть дубли старше этого объявления: с 03.11.2026', $lines[2]);
    }

    public function test_new_myhome_without_publication_date_says_it_is_pending(): void
    {
        $listing = fn (string $source, int $daysAgo): Listing => Listing::fromApi(RealEstateFake::listing([
            'source' => $source, 'published_at' => null, 'bumped_at' => null, 'first_seen_at' => now()->subDays($daysAgo)->toIso8601String(),
        ]), 'ru');

        $new = $listing('myhome_ge', 0);
        $this->assertSame('Дата публикации уточняется', $new->listedLine());
        $this->assertStringStartsWith('Впервые замечено: ', $new->otherDateLines()[0]);

        // Старше 7 дней дата уже не придёт, а у ss.ge её не бывает: «уточняется» было бы неправдой.
        foreach ([$listing('myhome_ge', 8), $listing('ss_ge', 0)] as $l) {
            $this->assertStringStartsWith('Впервые замечено: ', (string) $l->listedLine());
            $this->assertSame([], $l->otherDateLines());
        }
    }

    public function test_ss_without_creation_date_shows_first_seen(): void
    {
        $l = Listing::fromApi(RealEstateFake::listing([
            'source' => 'ss_ge', 'published_at' => null, 'bumped_at' => '2026-12-14T10:00:00+04:00',
            'first_seen_at' => '2026-12-02T08:00:00+04:00', 'older_duplicate_at' => null,
        ]), 'ru');

        $lines = $l->dateLines();
        $this->assertCount(2, $lines, 'старших дублей нет — третьей строки нет');
        $this->assertStringStartsWith('Впервые замечено: 02.12.2026', $lines[0]);
        $this->assertSame('Обновлено на портале: 14.12.2026 10:00', $lines[1]);
    }

    public function test_dates_fall_back_to_source_fields_before_real_estate_update(): void
    {
        // ss.ge: source_created_at — это orderDate, то есть поднятие, а не создание.
        $ss = Listing::fromApi(RealEstateFake::listing(['source' => 'ss_ge', 'source_created_at' => '2026-12-14T06:00:00+00:00', 'source_updated_at' => null]), 'ru');
        $this->assertNull($ss->publishedAt);
        $this->assertSame('2026-12-14 10:00', $ss->bumpedAt?->format('Y-m-d H:i'));

        $myhome = Listing::fromApi(RealEstateFake::listing(['source' => 'myhome_ge']), 'ru');
        $this->assertSame('2026-10-05 14:00', $myhome->publishedAt?->format('Y-m-d H:i'));
        $this->assertSame('2026-10-06 14:00', $myhome->bumpedAt?->format('Y-m-d H:i'));
    }

    public function test_number_is_read_from_portal_links(): void
    {
        $this->assertSame('27051074', Listing::numberFromUrl('https://www.myhome.ge/pr/27051074/'));
        $this->assertSame('24781146', Listing::numberFromUrl('https://www.myhome.ge/udzravi-qoneba/iyideba-2-otaxiani-bina-24781146/'));
        $this->assertSame('37793120', Listing::numberFromUrl('https://home.ss.ge/ka/udzravi-qoneba/qiravdeba-4-otaxiani-bina-37793120'));
        $this->assertNull(Listing::numberFromUrl('https://home.ss.ge/ka/udzravi-qoneba'));
        $this->assertNull(Listing::numberFromUrl(null));
    }
}
