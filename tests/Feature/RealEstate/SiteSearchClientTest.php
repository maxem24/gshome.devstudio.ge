<?php

namespace Tests\Feature\RealEstate;

use App\Access\OrgAccess;
use App\Crm\Exceptions\CrmForbidden;
use App\Enums\Direction;
use App\Models\ExchangeRate;
use App\Models\User;
use App\RealEstate\Exceptions\RealEstateBadRequest;
use App\RealEstate\Exceptions\RealEstateFiltersRequired;
use App\RealEstate\Exceptions\RealEstateRateLimited;
use App\RealEstate\Exceptions\RealEstateSearchRejected;
use App\RealEstate\Exceptions\RealEstateUnavailable;
use App\RealEstate\RealEstateClient;
use App\RealEstate\SiteSearchRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Support\RealEstateFake;
use Tests\TestCase;

class SiteSearchClientTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        RealEstateFake::configure();
        config(['search.developers' => ['*']]);
    }

    public function test_body_uses_arrays_numbers_and_skips_empty_and_forbidden_fields(): void
    {
        RealEstateFake::fake();
        $owner = User::factory()->owner()->create();

        $body = SiteSearchRequest::build($owner, [
            'deal' => 'sale', 'city_id' => '1', 'district_id' => ['3', '5'], 'subdistrict_id' => [],
            'property_type_id' => '2', 'price_usd_min' => '', 'price_usd_max' => '90000',
            'rooms' => ['2', '3'], 'area_min' => '40.5', 'area_max' => null,
            'phones' => '555', 'sort' => 'new', 'cursor' => 'x', 'per_page' => 50, 'source' => 'ss_ge', 'lang' => 'ru',
        ]);

        $this->assertSame([
            'deal_type_id' => [1], 'city_id' => [1], 'property_type_id' => [2], 'district_id' => [3, 5],
            'rooms' => [2, 3], 'price_usd_max' => 90000, 'area_min' => 40.5,
        ], $body);
    }

    public function test_five_plus_rooms_use_rooms_min_or_expanded_list(): void
    {
        RealEstateFake::fake();
        $owner = User::factory()->owner()->create();

        $only = SiteSearchRequest::build($owner, ['deal' => 'sale', 'rooms' => [5]]);
        $this->assertSame(5, $only['rooms_min']);
        $this->assertArrayNotHasKey('rooms', $only);

        $mixed = SiteSearchRequest::build($owner, ['deal' => 'sale', 'rooms' => [2, 5]]);
        $this->assertSame([2, 5, 6, 7, 8, 9, 10], $mixed['rooms']);
        $this->assertArrayNotHasKey('rooms_min', $mixed);
    }

    public function test_bedrooms_five_plus_becomes_bedrooms_min(): void
    {
        RealEstateFake::fake();
        $body = SiteSearchRequest::build(User::factory()->owner()->create(), ['deal' => 'sale', 'bedrooms' => ['5']]);

        $this->assertSame(5, $body['bedrooms_min']);
        $this->assertArrayNotHasKey('bedrooms', $body);
    }

    public function test_bedrooms_mixed(): void
    {
        RealEstateFake::fake();
        $body = SiteSearchRequest::build(User::factory()->owner()->create(), ['deal' => 'sale', 'bedrooms' => ['2', '5']]);

        $this->assertSame([2, 5, 6, 7, 8, 9, 10], $body['bedrooms']);
        $this->assertArrayNotHasKey('bedrooms_min', $body);
    }

    public function test_sale_agent_is_limited_to_sale(): void
    {
        RealEstateFake::fake();
        $lead = User::factory()->teamLead(direction: Direction::Sale)->create();

        $this->assertSame([1], SiteSearchRequest::build($lead, ['city_id' => 1])['deal_type_id']);
        $this->assertSame([1], SiteSearchRequest::build($lead, ['deal' => 'sale'])['deal_type_id']);
    }

    public function test_sale_agent_can_search_rent_via_the_hidden_option(): void
    {
        RealEstateFake::fake();
        $lead = User::factory()->teamLead(direction: Direction::Sale)->create();

        $this->assertSame([2], SiteSearchRequest::build($lead, ['deal' => 'rent'])['deal_type_id']);
    }

    public function test_unknown_deal_throws_forbidden(): void
    {
        RealEstateFake::fake();
        $lead = User::factory()->teamLead(direction: Direction::Sale)->create();

        $this->expectException(CrmForbidden::class);
        SiteSearchRequest::build($lead, ['deal' => 'lease']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_no_directions_throws_forbidden(): void
    {
        RealEstateFake::fake();
        $viewer = new User;
        $spy = \Mockery::mock('alias:'.OrgAccess::class);
        $spy->shouldReceive('directions')->andReturn([]);

        $this->expectException(CrmForbidden::class);
        SiteSearchRequest::build($viewer, ['city_id' => 1]);
    }

    public function test_post_is_never_retried_after_gateway_error(): void
    {
        RealEstateFake::fake(searchPosts: [
            Http::response('bad gateway', 502),
            Http::response(['data' => RealEstateFake::searchJob()], 202),
        ]);

        try {
            app(RealEstateClient::class)->startSearch(['city_id' => 1]);
            $this->fail('нет исключения');
        } catch (RealEstateUnavailable) {
        }
        Http::assertSentCount(1);
    }

    public function test_owner_without_choice_gets_both_deal_types(): void
    {
        RealEstateFake::fake();
        $owner = User::factory()->owner()->create();

        $this->assertSame([1, 2], SiteSearchRequest::build($owner, ['city_id' => 1])['deal_type_id']);
        $this->assertSame([2], SiteSearchRequest::build($owner, ['deal' => 'rent'])['deal_type_id']);
    }

    public function test_start_search_posts_json_and_returns_queued_status(): void
    {
        RealEstateFake::fake(searchPosts: [Http::response(['data' => RealEstateFake::searchJob()], 202)]);

        $status = app(RealEstateClient::class)->startSearch(['city_id' => [1], 'district_id' => [3]]);

        $this->assertSame('queued', $status->status);
        $this->assertSame('0b0e7d3a-5c1f-4a53-9a55-3a1f0c9d2e11', $status->id);
        $this->assertFalse($status->isFinished());
        $this->assertSame('skipped', $status->sites['ss_ge']['status']);
        Http::assertSent(fn (Request $r): bool => $r->method() === 'POST'
            && str_ends_with($r->url(), '/search-jobs')
            && $r->hasHeader('Content-Type', 'application/json')
            && $r->data() === ['city_id' => [1], 'district_id' => [3]]);
    }

    public function test_start_search_may_return_done_from_cache_with_listing_ids(): void
    {
        RealEstateFake::fake(searchPosts: [Http::response(['data' => RealEstateFake::searchJob(['status' => 'done', 'listings' => [['id' => 7], ['id' => 9]]])], 202)]);

        $status = app(RealEstateClient::class)->startSearch(['city_id' => 1]);

        $this->assertTrue($status->isFinished());
        $this->assertSame([7, 9], $status->listingIds);
    }

    public function test_filters_required_throws_dedicated_exception_without_down_marker(): void
    {
        RealEstateFake::fake(searchPosts: [Http::response(['error' => ['code' => 'filters_required', 'message' => 'Нужен фильтр']], 422)]);

        try {
            app(RealEstateClient::class)->startSearch([]);
            $this->fail('нет исключения');
        } catch (RealEstateFiltersRequired $e) {
            $this->assertNotSame('', $e->userMessage());
        }
        $this->assertFalse(Cache::has('real-estate:down'));
    }

    public function test_other_422_is_bad_request_and_429_is_rate_limited(): void
    {
        RealEstateFake::fake(searchPosts: [
            Http::response(['error' => ['code' => 'json_required']], 422),
            Http::response(['error' => ['code' => 'rate_limited']], 429, ['Retry-After' => '120']),
        ]);
        $client = app(RealEstateClient::class);

        try {
            $client->startSearch(['city_id' => 1]);
            $this->fail('нет исключения');
        } catch (RealEstateBadRequest) {
        }
        try {
            $client->startSearch(['city_id' => 1]);
            $this->fail('нет исключения');
        } catch (RealEstateRateLimited $e) {
            $this->assertSame(120, $e->retryAfter);
        }
        $this->assertFalse(Cache::has('real-estate:down'));
    }

    public function test_search_status_done_has_sites_listings_and_is_not_cached(): void
    {
        RealEstateFake::fake(searchGets: [
            Http::response(['data' => RealEstateFake::searchJob([
                'status' => 'done', 'found' => 3, 'truncated' => true, 'listings' => [['id' => 5]],
                'sites' => ['myhome_ge' => ['status' => 'done', 'found' => 3, 'pages_done' => 2, 'message' => 'Готово']],
            ])]),
            Http::response(['data' => RealEstateFake::searchJob(['status' => 'searching'])]),
        ]);
        $client = app(RealEstateClient::class);

        $done = $client->searchStatus('0b0e7d3a-5c1f-4a53-9a55-3a1f0c9d2e11');
        $this->assertTrue($done->isFinished());
        $this->assertTrue($done->truncated);
        $this->assertSame(3, $done->found);
        $this->assertSame([5], $done->listingIds);
        $this->assertSame(['status' => 'done', 'found' => 3, 'pages_done' => 2, 'message' => 'Готово'], $done->sites['myhome_ge']);

        $this->assertSame('searching', $client->searchStatus('0b0e7d3a-5c1f-4a53-9a55-3a1f0c9d2e11')->status);
        Http::assertSent(fn (Request $r): bool => $r->method() === 'GET' && str_contains($r->url(), 'lang='));
    }

    public function test_validation_failed_on_start_is_search_rejected_and_only_a_warning(): void
    {
        RealEstateFake::fake(searchPosts: [Http::response(['error' => ['code' => 'validation_failed', 'fields' => ['district_id' => 'Район 999999 не найден']]], 422)]);
        $log = Log::spy();

        try {
            app(RealEstateClient::class)->startSearch(['district_id' => [999999]]);
            $this->fail('нет исключения');
        } catch (RealEstateSearchRejected $e) {
            // Текст сервера — как есть (строкой или списком).
            $this->assertSame('Район 999999 не найден', $e->userMessage());
        }
        $log->shouldHaveReceived('warning')->once();
        $log->shouldNotHaveReceived('error');
        $this->assertFalse(Cache::has('real-estate:down'));
    }

    public function test_server_place_text_is_russian_only_other_languages_get_ours(): void
    {
        $e = RealEstateSearchRejected::fromFields('x', ['subdistrict_id' => ['Микрорайон «Самгори» …']]);
        app()->setLocale('en');

        $this->assertSame(__('gshome.search.rejected_district'), $e->userMessage());
        app()->setLocale('ru');
        $this->assertSame('Микрорайон «Самгори» …', $e->userMessage());
    }

    public function test_rejected_without_texts_falls_back_to_our_message(): void
    {
        RealEstateFake::fake(searchPosts: [Http::response(['error' => ['code' => 'validation_failed', 'fields' => ['subdistrict_id' => []]]], 422)]);

        try {
            app(RealEstateClient::class)->startSearch([]);
            $this->fail('нет исключения');
        } catch (RealEstateSearchRejected $e) {
            $this->assertSame(__('gshome.search.rejected_district'), $e->userMessage());
        }
    }

    public function test_site_note_is_kept_only_when_present(): void
    {
        $note = 'На myhome нет микрорайона «Шоссе Аэропорта» (Исани-Самгори) — по нему там не искали.';
        RealEstateFake::fake(searchGets: [Http::response(['data' => RealEstateFake::searchJob([
            'status' => 'done',
            'sites' => [
                'myhome_ge' => ['status' => 'done', 'found' => 40, 'pages_done' => 5, 'message' => "Готово. {$note}", 'note' => $note],
                'ss_ge' => ['status' => 'done', 'found' => 80, 'pages_done' => 5, 'message' => 'Готово'],
            ],
        ])])]);

        $sites = app(RealEstateClient::class)->searchStatus('0b0e7d3a-5c1f-4a53-9a55-3a1f0c9d2e11')->sites;

        $this->assertSame($note, $sites['myhome_ge']['note']);
        $this->assertArrayNotHasKey('note', $sites['ss_ge']);
    }

    public function test_search_status_404_is_bad_request(): void
    {
        RealEstateFake::fake(searchGets: [Http::response(['error' => ['code' => 'not_found']], 404)]);
        $log = Log::spy();

        $this->expectException(RealEstateBadRequest::class);
        try {
            app(RealEstateClient::class)->searchStatus('nope');
        } finally {
            $log->shouldNotHaveReceived('error');
        }
    }

    public function test_gel_price_is_converted_to_usd_by_nbg_rate(): void
    {
        RealEstateFake::fake();
        $owner = User::factory()->owner()->create();
        ExchangeRate::query()->create(['currency' => 'USD', 'rate' => '2.5000', 'valid_on' => now()->toDateString()]);

        $body = SiteSearchRequest::build($owner, ['deal' => 'rent', 'price_currency' => 'GEL', 'price_usd_min' => 1000, 'price_usd_max' => 2500]);
        $this->assertSame(400, $body['price_usd_min']);
        $this->assertSame(1000, $body['price_usd_max']);

        ExchangeRate::query()->delete();
        $body = SiteSearchRequest::build($owner, ['deal' => 'rent', 'price_currency' => 'GEL', 'price_usd_max' => 2500]);
        $this->assertArrayNotHasKey('price_usd_max', $body);
    }
}
