<?php

namespace Tests\Feature\Portals;

use App\Models\Phone;
use App\Models\User;
use App\Portals\DraftBuilder;
use App\RealEstate\Listing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\Support\RealEstateFake;
use Tests\TestCase;

class DraftBuilderTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER_E164 = '+995577111222';

    private const OWNER_DIGITS = '577111222';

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

    public function test_unknown_city_gives_empty_slug(): void
    {
        $draft = (new DraftBuilder)->build($this->listing(['city' => ['title' => 'Кутаиси']]), $this->agent('+995555000111'));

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

    public function test_chosen_phone_must_be_the_agents_own(): void
    {
        $agent = $this->agent('+995555000111', '+995555000222');

        $draft = (new DraftBuilder)->build($this->listing(), $agent, '+995555000222');
        $this->assertSame('555000222', $draft->contactPhone);

        $this->expectException(InvalidArgumentException::class);
        (new DraftBuilder)->build($this->listing(), $agent, self::OWNER_E164);
    }

    public function test_phone_of_another_agent_is_refused(): void
    {
        $agent = $this->agent('+995555000111');
        $this->agent('+995555000999');

        $this->expectException(InvalidArgumentException::class);
        (new DraftBuilder)->build($this->listing(), $agent, '+995555000999');
    }

    public function test_agent_without_phones_gives_empty_phone(): void
    {
        $draft = (new DraftBuilder)->build($this->listing(), $this->agent());

        $this->assertSame('', $draft->contactPhone);
    }
}
