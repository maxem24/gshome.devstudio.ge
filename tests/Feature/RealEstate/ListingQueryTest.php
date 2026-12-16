<?php

namespace Tests\Feature\RealEstate;

use App\Enums\Direction;
use App\Enums\ListingScope;
use App\Models\Company;
use App\Models\CompanyExchange;
use App\Models\Phone;
use App\Models\User;
use App\RealEstate\Exceptions\TooManyPhones;
use App\RealEstate\ListingQuery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Support\RealEstateFake;
use Tests\TestCase;

class ListingQueryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        RealEstateFake::configure();
        RealEstateFake::fake();
    }

    public function test_renting_agent_gets_only_rent_even_when_asking_for_sale(): void
    {
        $lead = User::factory()->teamLead(direction: Direction::Rent)->create();

        $this->assertSame('2', ListingQuery::params($lead, [], null)['deal_type_id']);
        $this->assertSame('2', ListingQuery::params($lead, ['direction' => ['value' => 'sale']], null)['deal_type_id']);
    }

    public function test_both_directions_and_switcher(): void
    {
        $lead = User::factory()->teamLead()->create(['both_directions' => true]);

        $this->assertSame('1,2', ListingQuery::params($lead, [], null)['deal_type_id']);
        $this->assertSame('2', ListingQuery::params($lead, ['direction' => ['value' => 'rent']], null)['deal_type_id']);
    }

    public function test_filters_map_to_api_parameters(): void
    {
        $owner = User::factory()->owner()->create();

        $p = ListingQuery::params($owner, [
            'price' => ['min' => '50000', 'max' => '120000'],
            'location' => ['city_id' => '1', 'district_id' => '3'],
            'area' => ['min' => '40', 'max' => null],
            'rooms' => ['values' => ['2', '5+']],
            'property_type' => ['value' => '1'],
            'source' => ['value' => 'ss_ge'],
            'owners_only' => ['isActive' => true],
            'created' => ['from' => '2026-10-01', 'until' => '2026-10-09'],
            'sort' => ['value' => 'price_desc'],
        ], 'Ваке');

        $this->assertSame('50000', $p['price_usd_min']);
        $this->assertSame('120000', $p['price_usd_max']);
        $this->assertSame('1', $p['city_id']);
        $this->assertSame('3', $p['district_id']);
        $this->assertSame('40', $p['area_min']);
        $this->assertArrayNotHasKey('area_max', $p);
        $this->assertSame('2,5+', $p['rooms']);
        $this->assertSame('1', $p['property_type_id']);
        $this->assertSame('ss_ge', $p['source']);
        $this->assertSame('1', $p['is_owner']);
        $this->assertSame('2026-10-01', $p['created_since']);
        $this->assertSame('2026-10-09', $p['created_until']);
        $this->assertSame('-price_usd', $p['sort']);
        $this->assertSame('Ваке', $p['q']);
        $this->assertSame('50', $p['per_page']);
    }

    public function test_short_search_is_ignored(): void
    {
        $this->assertArrayNotHasKey('q', ListingQuery::params(User::factory()->owner()->create(), [], 'В'));
    }

    public function test_ownership_filters_use_identifiable_phones(): void
    {
        [$a, $b, $c] = Company::factory()->count(3)->create()->all();
        CompanyExchange::create(['company_a_id' => $a->id, 'company_b_id' => $b->id, 'enabled' => true]);
        $lead = User::factory()->teamLead($a)->create();
        $pa = Phone::factory()->create(['company_id' => $a->id])->number;
        $pb = Phone::factory()->create(['company_id' => $b->id])->number;
        $pc = Phone::factory()->create(['company_id' => $c->id])->number;

        $ours = explode(',', ListingQuery::params($lead, ['ownership' => ['value' => 'ours']], null)['phones']);
        $this->assertEqualsCanonicalizing([$pa, $pb], $ours);
        $this->assertNotContains($pc, $ours);

        $others = ListingQuery::params($lead, ['ownership' => ['value' => 'others']], null);
        $this->assertEqualsCanonicalizing([$pa, $pb], explode(',', $others['exclude_phones']));
    }

    public function test_employee_filter_only_for_identifiable_people(): void
    {
        $a = Company::factory()->create();
        $lead = User::factory()->teamLead($a)->create();
        $colleague = User::factory()->agent($lead)->create();
        $phone = Phone::factory()->heldBy($colleague)->create()->number;
        $stranger = User::factory()->teamLead()->create(); // другая компания без обмена
        Phone::factory()->heldBy($stranger)->create();

        $this->assertSame($phone, ListingQuery::params($lead, ['employee' => ['value' => (string) $colleague->id]], null)['phones']);
        $this->assertNull(ListingQuery::params($lead, ['employee' => ['value' => (string) $stranger->id]], null));
    }

    public function test_garbage_dates_are_ignored(): void
    {
        $p = ListingQuery::params(User::factory()->owner()->create(), [
            'created' => ['from' => '2026-13-45', 'until' => 'garbage'],
        ], null);

        $this->assertArrayNotHasKey('created_since', $p);
        $this->assertArrayNotHasKey('created_until', $p);
    }

    public function test_more_than_500_numbers_is_refused_for_ours(): void
    {
        $company = Company::factory()->create();
        $lead = User::factory()->teamLead($company)->create();
        Phone::factory()->count(ListingQuery::MAX_PHONES + 1)->create(['company_id' => $company->id]);

        $this->expectException(TooManyPhones::class);
        ListingQuery::params($lead, ['ownership' => ['value' => 'ours']], null);
    }

    public function test_more_than_500_numbers_is_refused_for_others(): void
    {
        $company = Company::factory()->create();
        $lead = User::factory()->teamLead($company)->create();
        Phone::factory()->count(ListingQuery::MAX_PHONES + 1)->create(['company_id' => $company->id]);

        $this->expectException(TooManyPhones::class);
        ListingQuery::params($lead, ['ownership' => ['value' => 'others']], null);
    }

    public function test_ours_without_any_numbers_means_empty_result_without_request(): void
    {
        $lead = User::factory()->teamLead()->create();

        $this->assertNull(ListingQuery::params($lead, ['ownership' => ['value' => 'ours']], null));
    }

    public function test_phone_filters_ignored_when_disabled(): void
    {
        RealEstateFake::configure(phoneFilters: false);
        $lead = User::factory()->teamLead()->create();
        Phone::factory()->heldBy($lead)->create();

        $p = ListingQuery::params($lead, ['ownership' => ['value' => 'ours']], null);
        $this->assertArrayNotHasKey('phones', $p);
    }

    public function test_garbage_filter_values_are_ignored_without_errors(): void
    {
        $owner = User::factory()->owner()->create();

        $p = ListingQuery::params($owner, [
            'rooms' => ['values' => 'x'],
            'price' => 'x',
            'area' => ['min' => ['1'], 'max' => ['2']],
            'location' => ['city_id' => ['1'], 'district_id' => ['2']],
            'direction' => ['value' => ['sale']],
            'created' => ['from' => ['x'], 'until' => 5],
            'sort' => ['value' => ['price_desc']],
            'source' => ['value' => ['ss_ge']],
            'property_type' => 'x',
            'employee' => ['value' => ['1']],
            'ownership' => ['value' => ['ours']],
        ], null);

        $this->assertIsArray($p);
        foreach (['rooms', 'price_usd_min', 'area_min', 'area_max', 'city_id', 'district_id', 'created_since', 'created_until', 'sort', 'source', 'property_type_id'] as $key) {
            $this->assertArrayNotHasKey($key, $p, $key);
        }
    }

    public function test_garbage_scalar_values_are_not_sent_to_the_api(): void
    {
        $owner = User::factory()->owner()->create();

        $p = ListingQuery::params($owner, [
            'location' => ['city_id' => 'abc', 'district_id' => '-3'],
            'price' => ['min' => '-1e9', 'max' => 'NaN'],
            'area' => ['min' => '-5', 'max' => 'x'],
            'source' => ['value' => 'evil'],
            'property_type' => ['value' => '1.5'],
            'employee' => ['value' => 'abc'],
        ], null);

        $this->assertIsArray($p);
        foreach (['city_id', 'district_id', 'price_usd_min', 'price_usd_max', 'area_min', 'area_max', 'source', 'property_type_id', 'phones'] as $key) {
            $this->assertArrayNotHasKey($key, $p, $key);
        }

        $ok = ListingQuery::params($owner, [
            'location' => ['city_id' => '1', 'district_id' => '2'], 'price' => ['min' => '100.5', 'max' => '0'],
            'source' => ['value' => 'ss_ge'], 'property_type' => ['value' => '3'],
        ], null);
        $this->assertSame(['1', '2', '100.5', '0', 'ss_ge', '3'], [$ok['city_id'], $ok['district_id'], $ok['price_usd_min'], $ok['price_usd_max'], $ok['source'], $ok['property_type_id']]);
    }

    public function test_non_numeric_employee_is_no_filter_and_no_database_error(): void
    {
        $owner = User::factory()->owner()->create();

        foreach (['abc', '1.5', '99999999999999999999', '-1', ''] as $value) {
            $p = ListingQuery::params($owner, ['employee' => ['value' => $value]], null);
            $this->assertIsArray($p, $value);
            $this->assertArrayNotHasKey('phones', $p, $value);
        }
    }

    public function test_reversed_date_range_is_swapped_so_the_api_does_not_answer_422(): void
    {
        $owner = User::factory()->owner()->create();

        $p = ListingQuery::params($owner, ['created' => ['from' => '2026-10-09', 'until' => '2026-10-01']], null);
        $this->assertSame(['2026-10-01', '2026-10-09'], [$p['created_since'], $p['created_until']]);

        $p = ListingQuery::params($owner, ['created' => ['from' => '2026-10-05', 'until' => '2026-10-05']], null);
        $this->assertSame(['2026-10-05', '2026-10-05'], [$p['created_since'], $p['created_until']]);
    }

    public function test_search_is_cut_to_the_api_limit(): void
    {
        $owner = User::factory()->owner()->create();

        $p = ListingQuery::params($owner, [], str_repeat('ж', 150));
        $this->assertSame(100, mb_strlen($p['q']));

        $this->assertSame(str_repeat('a', 100), ListingQuery::params($owner, [], str_repeat('a', 100))['q']);
    }

    public function test_search_shorter_than_two_after_cut_is_not_sent(): void
    {
        $owner = User::factory()->owner()->create();

        $p = ListingQuery::params($owner, [], 'a'.str_repeat(' ', 99).'текст');
        $this->assertArrayNotHasKey('q', $p);
    }

    public function test_id_with_trailing_newline_is_no_filter(): void
    {
        $owner = User::factory()->owner()->create();

        $p = ListingQuery::params($owner, ['location' => ['city_id' => "7\n"]], null);
        $this->assertArrayNotHasKey('city_id', $p);
    }

    public function test_ids_with_leading_zeros_or_zero_are_no_filter(): void
    {
        $owner = User::factory()->owner()->create();

        foreach (['007', '0', '00'] as $value) {
            $p = ListingQuery::params($owner, [
                'location' => ['city_id' => $value, 'district_id' => $value],
                'property_type' => ['value' => $value],
                'employee' => ['value' => $value],
            ], null);
            $this->assertIsArray($p, $value);
            foreach (['city_id', 'district_id', 'property_type_id', 'phones'] as $key) {
                $this->assertArrayNotHasKey($key, $p, "{$key}={$value}");
            }
        }
    }

    public function test_others_excludes_only_phones_of_visible_companies(): void
    {
        $a = Company::factory()->create();
        $lead = User::factory()->teamLead($a)->create();
        $mine = Phone::factory()->heldBy($lead)->create()->number;
        $hidden = User::factory()->teamLead()->create(); // другая компания без обмена
        $hiddenPhone = Phone::factory()->heldBy($hidden)->create()->number;

        $p = ListingQuery::params($lead, ['ownership' => ['value' => 'others']], null);

        $this->assertSame($mine, $p['exclude_phones']);
        $this->assertStringNotContainsString($hiddenPhone, $p['exclude_phones']);
    }

    public function test_rooms_only_from_the_known_list(): void
    {
        $owner = User::factory()->owner()->create();

        $p = ListingQuery::params($owner, ['rooms' => ['values' => ['2', 'abc', '99', ['3'], '5+']]], null);

        $this->assertSame('2,5+', $p['rooms']);
        $this->assertArrayNotHasKey('rooms', ListingQuery::params($owner, ['rooms' => ['values' => ['abc']]], null));
    }

    public function test_scope_owners_sends_is_owner_and_does_not_widen_direction(): void
    {
        $lead = User::factory()->teamLead(direction: Direction::Rent)->create();

        $p = ListingQuery::params($lead, ['direction' => ['value' => 'sale']], null, ListingScope::Owners);

        $this->assertSame('2', $p['deal_type_id']);
        $this->assertSame('1', $p['is_owner']);
    }

    public function test_scope_agencies_sends_is_agency_and_drops_owners_only(): void
    {
        $owner = User::factory()->owner()->create();

        $p = ListingQuery::params($owner, ['owners_only' => ['isActive' => true]], null, ListingScope::Agencies);

        $this->assertSame('1', $p['is_agency']);
        $this->assertArrayNotHasKey('is_owner', $p);
    }

    public function test_scope_our_agency_is_the_viewers_company_and_its_exchange_partners(): void
    {
        [$a, $b, $c] = Company::factory()->count(3)->create()->all();
        $exchange = CompanyExchange::create(['company_a_id' => $a->id, 'company_b_id' => $b->id, 'enabled' => true]);
        [$leadA, $leadB, $leadC] = array_map(fn (Company $company): User => User::factory()->teamLead($company)->create(), [$a, $b, $c]);
        [$pa, $pb, $pc] = array_map(fn (User $lead): string => Phone::factory()->heldBy($lead)->create()->number, [$leadA, $leadB, $leadC]);
        $companyOwner = User::factory()->companyOwner($a)->create();
        $phones = fn (User $viewer): array => explode(',', ListingQuery::params($viewer, [], null, ListingScope::OurAgency)['phones']);

        $this->assertSame('own', ListingQuery::params($leadA, [], null, ListingScope::OurAgency)['phones_match']);
        $this->assertArrayNotHasKey('phones_match', ListingQuery::params($leadA, ['ownership' => ['value' => 'ours']], null));
        $this->assertEqualsCanonicalizing([$pa, $pb], $phones($leadA));
        $this->assertEqualsCanonicalizing([$pa, $pb], $phones($leadB));
        $this->assertEqualsCanonicalizing([$pa, $pb], $phones($companyOwner));
        $this->assertSame([$pc], $phones($leadC));

        $exchange->update(['enabled' => false]);
        $this->assertSame([$pa], $phones($leadA));
        $this->assertSame([$pb], $phones($leadB));
    }

    public function test_scope_our_agency_without_any_number_is_empty(): void
    {
        $lead = User::factory()->teamLead()->create();

        $this->assertNull(ListingQuery::params($lead, [], null, ListingScope::OurAgency));
    }

    public function test_scope_our_agency_for_the_group_owner_is_every_active_company(): void
    {
        [$a, $b] = Company::factory()->count(2)->create()->all();
        $owner = User::factory()->owner()->create();
        $pa = Phone::factory()->create(['company_id' => $a->id])->number;
        $pb = Phone::factory()->create(['company_id' => $b->id])->number;

        $phones = explode(',', ListingQuery::params($owner, [], null, ListingScope::OurAgency)['phones']);

        $this->assertEqualsCanonicalizing([$pa, $pb], $phones);
    }

    public function test_scope_mine_is_only_the_signed_in_persons_phones(): void
    {
        $lead = User::factory()->teamLead()->create();
        $agent = User::factory()->agent($lead)->create();
        $mine = Phone::factory()->heldBy($agent)->create()->number;
        $colleague = Phone::factory()->heldBy($lead)->create()->number;

        $mineParams = ListingQuery::params($agent, [], null, ListingScope::Mine);
        $this->assertSame($mine, $mineParams['phones']);
        $this->assertSame('0', $mineParams['only_primary']);
        $this->assertStringNotContainsString($colleague, $mineParams['phones']);
        $this->assertNull(ListingQuery::params(User::factory()->agent($lead)->create(), [], null, ListingScope::Mine));
    }

    public function test_phone_scopes_are_empty_when_phone_filters_are_disabled(): void
    {
        RealEstateFake::configure(phoneFilters: false);
        $lead = User::factory()->teamLead()->create();
        Phone::factory()->heldBy($lead)->create();

        $this->assertNull(ListingQuery::params($lead, [], null, ListingScope::OurAgency));
        $this->assertNull(ListingQuery::params($lead, [], null, ListingScope::Mine));
    }

    public function test_scope_our_agency_keeps_the_others_ownership_filter(): void
    {
        $company = Company::factory()->create();
        $lead = User::factory()->teamLead($company)->create();
        Phone::factory()->heldBy($lead)->create();

        // «Другие компании» + «Наше агентство» — пересечение пустое, а не наши объявления.
        $this->assertNull(ListingQuery::params($lead, ['ownership' => ['value' => 'others']], null, ListingScope::OurAgency));
        $this->assertNull(ListingQuery::params($lead, ['ownership' => ['value' => 'others']], null, ListingScope::Mine));
    }

    public function test_newest_first_leaves_the_order_to_the_api_default(): void
    {
        $this->assertNull(ListingQuery::sortParam('new'));
        $this->assertNull(ListingQuery::sortParam(null));
        $this->assertSame('-price_usd', ListingQuery::sortParam('price_desc'));
    }

    public function test_subdistricts_go_as_a_comma_list_and_junk_is_dropped(): void
    {
        $owner = User::factory()->owner()->create();

        $p = ListingQuery::params($owner, ['location' => ['city_id' => '1', 'district_id' => '4', 'subdistrict_ids' => ['31', '33', 'x', '-2', '31']]], null);
        $this->assertSame('31,33', $p['subdistrict_id']);

        $none = ListingQuery::params($owner, ['location' => ['city_id' => '1', 'district_id' => '4', 'subdistrict_ids' => []]], null);
        $this->assertArrayNotHasKey('subdistrict_id', $none);
    }

    public function test_place_expands_whole_district_beside_subdistricts_of_another(): void
    {
        RealEstateFake::fake();
        $row = fn (int $id): array => ['id' => $id, 'slug' => (string) $id, 'title_ka' => "s{$id}", 'title_en' => "s{$id}", 'title_ru' => "s{$id}"];
        foreach ([10 => [$row(101), $row(102)], 20 => [$row(201), $row(202)], 30 => []] as $district => $subs) {
            Cache::put('real-estate:dict:subdistricts:'.md5(serialize(['district_id' => $district])), $subs, 3600);
        }

        // Один район — как есть; целый район 20 рядом с микрорайоном района 10 — раскрыт в свои.
        $this->assertSame([[10], [101]], ListingQuery::place(['district_ids' => ['10'], 'subdistrict_ids' => ['101']]));
        $this->assertSame([[10, 20], [101, 201, 202]], ListingQuery::place(['district_ids' => [10, 20], 'subdistrict_ids' => [101]]));
        // Целый район без микрорайонов не выразить: микрорайоны не передаём.
        $this->assertSame([[10, 30], []], ListingQuery::place(['district_ids' => [10, 30], 'subdistrict_ids' => [101]]));
        // Старое состояние с одним районом.
        $this->assertSame([[10], []], ListingQuery::place(['district_id' => '10']));
    }

    public function test_price_filter_goes_in_its_currency(): void
    {
        $owner = User::factory()->owner()->create();

        $gel = ListingQuery::params($owner, ['price' => ['min' => '1000', 'max' => '3000', 'currency' => 'GEL']], null);
        $this->assertSame(['1000', '3000'], [$gel['price_gel_min'], $gel['price_gel_max']]);
        $this->assertArrayNotHasKey('price_usd_min', $gel);

        $usd = ListingQuery::params($owner, ['price' => ['max' => '800']], null);
        $this->assertSame('800', $usd['price_usd_max']);
    }
}
