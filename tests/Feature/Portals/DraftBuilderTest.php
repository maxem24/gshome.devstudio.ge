<?php

namespace Tests\Feature\Portals;

use App\Models\Phone;
use App\Models\User;
use App\Portals\DraftBuilder;
use App\RealEstate\Listing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Support\RealEstateFake;
use Tests\TestCase;

class DraftBuilderTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER_E164 = '+995577111222';

    private const OWNER_DIGITS = '577111222';

    protected function setUp(): void
    {
        parent::setUp();

        // Город в черновике — по id через справочник cities Real Estate.
        RealEstateFake::configure();
        Http::fake(['*/dictionaries/cities' => Http::response(['data' => [
            ['id' => 1, 'slug' => 'tbilisi', 'title_ru' => 'Тбилиси'],
            ['id' => 7, 'slug' => 'batumi', 'title_ru' => 'Батуми'],
        ]])]);
    }

    /** @param  array<string, mixed>  $overrides */
    private function listing(array $overrides = []): Listing
    {
        return Listing::fromApi(RealEstateFake::listing(array_replace_recursive([
            'contact' => ['name' => 'Владелец Иван', 'phone' => self::OWNER_DIGITS, 'phone_e164' => self::OWNER_E164],
            'condition_slug' => 'newly_renovated', 'building_status_slug' => 'new_building',
        ], $overrides)), 'ru');
    }

    private function agent(string ...$numbers): User
    {
        $agent = User::factory()->teamLead()->create(['name' => 'Агент Нино']);
        foreach ($numbers as $number) {
            Phone::factory()->heldBy($agent)->create(['number' => $number]);
        }

        return $agent;
    }

    public function test_yard_area_goes_only_with_houses(): void
    {
        $house = (new DraftBuilder)->build($this->listing(['property_type' => ['id' => 2, 'slug' => 'house', 'title' => 'Дом'], 'yard_area' => 1000]), $this->agent());
        $flat = (new DraftBuilder)->build($this->listing(['yard_area' => 1000]), $this->agent());

        $this->assertSame(1000.0, $house->yardArea);
        $this->assertNull($flat->yardArea);
    }

    public function test_contact_is_the_agent_not_the_owner(): void
    {
        $draft = (new DraftBuilder)->build($this->listing(), $this->agent('+995555000111'));

        $this->assertSame('Агент Нино', $draft->contactName);
        $this->assertSame('555000111', $draft->contactPhone);
    }

    public function test_no_owner_data_in_any_field(): void
    {
        $listing = $this->listing([
            'description' => ['ru' => 'Хозяин: звоните +995 577 11 12 22 или 577-11-12-22. Второй 599 333 444.'],
            'cluster' => ['id' => 5, 'match' => 'full', 'min_confidence' => 100, 'listings_count' => 2,
                'phones_e164' => [self::OWNER_E164, '+995599333444'],
                'listings' => [['id' => 41, 'source' => 'myhome_ge', 'seller' => [], 'contact' => ['name' => 'Копия', 'phone_e164' => '+995599333444']]]],
        ]);
        $this->assertNotEmpty($listing->clusterPhonesE164, 'precondition');

        $draft = (new DraftBuilder)->build($listing, $this->agent('+995555000111'));
        $dump = json_encode(get_object_vars($draft), JSON_UNESCAPED_UNICODE);

        foreach ([self::OWNER_DIGITS, '577 11 12 22', '577-11-12-22', '599333444', '599 333 444', 'Владелец Иван', 'Копия'] as $leak) {
            $this->assertStringNotContainsString($leak, $dump);
        }
    }

    public function test_fields_are_taken_as_they_are(): void
    {
        $draft = (new DraftBuilder)->build($this->listing(), $this->agent('+995555000111'));

        $this->assertSame('sale', $draft->dealType);
        $this->assertSame('apartment', $draft->propertyType);
        $this->assertSame('tbilisi', $draft->city); // slug таблиц порталов, а не название
        $this->assertSame('Ваке-Сабуртало', $draft->district);
        $this->assertSame(41.71, $draft->lat);
        $this->assertSame(44.77, $draft->lng);
        $this->assertSame(65.0, $draft->areaTotal);
        $this->assertSame(2, $draft->rooms);
        $this->assertSame(5, $draft->floor);
        $this->assertSame(9, $draft->floorsTotal);
        $this->assertSame('newly_renovated', $draft->condition);
        $this->assertSame('new_building', $draft->buildingStatus);
        $this->assertSame(90000.0, $draft->priceUsd);
        $this->assertSame(243000.0, $draft->priceGel);
        $this->assertSame('GEL', $draft->currency);
        $this->assertSame('Описание', $draft->description);
        $this->assertSame(['elevator'], $draft->amenitySlugs);
    }

    public function test_html_description_becomes_plain_text(): void
    {
        $this->assertSame("Строка 1\n\nСтрока 2 & \"дом\"", DraftBuilder::plainText('Строка 1<br /> <br /> <b>Строка 2</b> &amp; &quot;дом&quot;<br/>'));
    }

    public function test_unknown_city_gives_empty_slug(): void
    {
        $draft = (new DraftBuilder)->build($this->listing(['city' => ['id' => 999, 'title' => 'Кутаиси']]), $this->agent('+995555000111'));

        $this->assertSame('', $draft->city);
    }

    public function test_property_type_comes_from_real_estate_slug(): void
    {
        $agent = $this->agent('+995555000111');

        $this->assertSame('house', (new DraftBuilder)->build($this->listing(['property_type' => ['slug' => 'house']]), $agent)->propertyType);
        $this->assertSame('', (new DraftBuilder)->build($this->listing(['property_type' => ['slug' => 'castle']]), $agent)->propertyType);
        $this->assertSame('', (new DraftBuilder)->build($this->listing(['property_type' => null]), $agent)->propertyType);
    }

    public function test_empty_fields_stay_null(): void
    {
        $draft = (new DraftBuilder)->build($this->listing([
            'district' => null, 'address' => null, 'lat' => null, 'lng' => null, 'area_total' => null, 'rooms' => null,
            'floor' => null, 'floors_total' => null, 'price' => ['usd' => null, 'gel' => null],
            'condition_slug' => null, 'building_status_slug' => null, 'description' => ['ru' => null, 'ka' => null],
        ]), $this->agent('+995555000111'));

        foreach (['district', 'street', 'streetNumber', 'lat', 'lng', 'areaTotal', 'rooms', 'bedrooms', 'floor', 'floorsTotal',
            'condition', 'buildingStatus', 'priceUsd', 'priceGel', 'subdistrict'] as $field) {
            $this->assertNull($draft->{$field}, $field);
        }
        $this->assertSame('', $draft->description);
    }

    public function test_photos_are_full_urls_main_first_without_thumbnails(): void
    {
        $draft = (new DraftBuilder)->build($this->listing(['images' => [
            ['url' => 'https://re.test/storage/2.webp', 'url_thumb' => 'https://re.test/storage/2_t.webp', 'is_main' => false],
            ['url' => 'https://re.test/storage/1.webp', 'url_thumb' => 'https://re.test/storage/1_t.webp', 'is_main' => true],
        ]]), $this->agent('+995555000111'));

        $this->assertSame(['https://re.test/storage/1.webp', 'https://re.test/storage/2.webp'], $draft->photoUrls);
    }

    public function test_address_is_split_into_street_and_number(): void
    {
        $draft = (new DraftBuilder)->build($this->listing(['address' => 'ул. Чавчавадзе, 10']), $this->agent('+995555000111'));

        $this->assertSame('ул. Чавчавадзе', $draft->street);
        $this->assertSame('10', $draft->streetNumber);
    }

    public function test_address_without_number_is_kept_as_street(): void
    {
        $draft = (new DraftBuilder)->build($this->listing(['address' => 'ул. Чавчавадзе']), $this->agent('+995555000111'));

        $this->assertSame('ул. Чавчавадзе', $draft->street);
        $this->assertNull($draft->streetNumber);
    }

    public function test_first_phone_by_id_is_used_by_default(): void
    {
        $agent = $this->agent('+995555000111', '+995555000222');

        $this->assertSame('555000111', (new DraftBuilder)->build($this->listing(), $agent)->contactPhone);
    }

    public function test_office_phone_of_the_agent_is_not_the_contact(): void
    {
        $agent = $this->agent();
        Phone::factory()->heldBy($agent)->office()->create(['number' => '+995555000999']);
        Phone::factory()->heldBy($agent)->create(['number' => '+995555000222']);

        $this->assertSame('555000222', (new DraftBuilder)->build($this->listing(), $agent)->contactPhone);
    }

    public function test_agent_without_phones_gives_empty_phone(): void
    {
        $draft = (new DraftBuilder)->build($this->listing(), $this->agent());

        $this->assertSame('', $draft->contactPhone);
    }

    public function test_city_slug_is_resolved_by_id_through_the_cities_dictionary(): void
    {
        $agent = $this->agent('+995555000111');

        $this->assertSame('tbilisi', (new DraftBuilder)->build($this->listing(), $agent)->city);
        $this->assertSame('batumi', (new DraftBuilder)->build($this->listing(['city' => ['id' => 7, 'title' => 'Батуми']]), $agent)->city);
        $this->assertSame('', (new DraftBuilder)->build($this->listing(['city' => ['id' => 999, 'title' => 'Нигде']]), $agent)->city);
        $this->assertSame('', (new DraftBuilder)->build($this->listing(['city' => null]), $agent)->city);
    }

    public function test_city_dictionary_failure_gives_empty_city(): void
    {
        Cache::put('real-estate:down', true, 30); // Real Estate недавно не отвечал: справочник не прочитать

        $this->assertSame('', (new DraftBuilder)->build($this->listing(), $this->agent('+995555000111'))->city);
    }

    public function test_rebuild_keeps_agent_address_condition_and_areas(): void
    {
        $agent = $this->agent('+995555000111');
        $listing = $this->listing([
            'district' => ['id' => 1, 'title' => 'Глдани'],
            'address' => 'Бочоришвили 12',
            'lat' => 41.8,
            'lng' => 44.9,
            'condition_slug' => 'newly_renovated',
            'area_total' => 120.0,
            'property_type' => ['id' => 2, 'slug' => 'house', 'title' => 'Дом'],
            'yard_area' => 500.0,
        ]);
        $ours = (new DraftBuilder)->build($listing, $agent)->toArray();
        $ours['district'] = 'Сабуртало';
        $ours['street'] = 'Бочоришвили';
        $ours['streetNumber'] = '12';
        $ours['lat'] = 41.72;
        $ours['lng'] = 44.78;
        $ours['condition'] = 'white_frame';
        $ours['areaTotal'] = 140.0;
        $ours['yardArea'] = 600.0;
        $ours['agentEdited'] = DraftBuilder::PLACE_FIELDS;

        $draft = (new DraftBuilder)->rebuild($listing, $agent, $ours);

        $this->assertSame('Сабуртало', $draft->district);
        $this->assertSame('Бочоришвили', $draft->street);
        $this->assertSame('12', $draft->streetNumber);
        $this->assertSame(41.72, $draft->lat);
        $this->assertSame(44.78, $draft->lng);
        $this->assertSame('white_frame', $draft->condition);
        $this->assertSame(140.0, $draft->areaTotal);
        $this->assertSame(600.0, $draft->yardArea);
    }

    public function test_rebuild_takes_fresh_site_values_for_place_fields_the_agent_did_not_edit(): void
    {
        // Ревью #27: в копии лежит вся первая сборка — непустое значение ещё не правка агента.
        $agent = $this->agent('+995555000111');
        $old = $this->listing(['address' => 'Старая 1', 'condition_slug' => 'old_renovated', 'area_total' => 80.0]);
        $ours = (new DraftBuilder)->build($old, $agent)->toArray();
        $ours['street'] = 'Агентская';
        $ours['agentEdited'] = ['street'];
        $fresh = $this->listing(['address' => 'Новая 2', 'condition_slug' => 'newly_renovated', 'area_total' => 95.0]);

        $draft = (new DraftBuilder)->rebuild($fresh, $agent, $ours);

        $this->assertSame('Агентская', $draft->street);
        $this->assertSame('newly_renovated', $draft->condition);
        $this->assertSame(95.0, $draft->areaTotal);
        $this->assertSame(['street'], $draft->agentEdited);
    }

    public function test_old_copy_without_agent_edits_list_takes_site_values(): void
    {
        $agent = $this->agent('+995555000111');
        $ours = (new DraftBuilder)->build($this->listing(['area_total' => 80.0]), $agent)->toArray();
        unset($ours['agentEdited']);

        $this->assertSame(95.0, (new DraftBuilder)->rebuild($this->listing(['area_total' => 95.0]), $agent, $ours)->areaTotal);
    }

    public function test_district_is_taken_in_georgian_from_the_dictionary(): void
    {
        // Ревью #27: MyHome кладёт район в адрес на всех языках одной строкой — не на языке агента.
        Http::fake(['*/dictionaries/districts*' => Http::response(['data' => [
            ['id' => 1, 'title_ka' => 'ვაკე-საბურთალო', 'title_ru' => 'Ваке-Сабуртало'],
        ]])]);

        $this->assertSame('ვაკე-საბურთალო', (new DraftBuilder)->build($this->listing(), $this->agent('+995555000111'))->district);
    }
}
