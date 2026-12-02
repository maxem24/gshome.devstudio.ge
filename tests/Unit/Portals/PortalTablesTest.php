<?php

namespace Tests\Unit\Portals;

use App\Portals\PortalTables;
use App\RealEstate\Exceptions\RealEstateException;
use App\RealEstate\RealEstateClient;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Support\RealEstateFake;
use Tests\TestCase;

class PortalTablesTest extends TestCase
{
    /** Фейк ставим сами: тесты про сбой Real Estate задают свои ответы. */
    protected bool $fakePortalCodes = false;

    /** Http::fake дописывает заглушки к прежним (первая совпавшая побеждает): новый ответ API — на чистом клиенте. */
    private function fakeHttp(mixed $response): void
    {
        $this->app->forgetInstance(HttpFactory::class);
        Http::clearResolvedInstances();
        Http::fake(['*/dictionaries/portal-codes' => $response]);
    }

    private function fakeCodes(): void
    {
        RealEstateFake::fakePortalCodes();
    }

    public function test_codes_come_from_the_real_estate_snapshot(): void
    {
        $this->fakeCodes();

        $this->assertSame(4, PortalTables::id('ssge', 'deal_types', 'sale'));
        $this->assertSame(1, PortalTables::id('ssge', 'deal_types', 'rent'));
        $this->assertSame(4, PortalTables::id('ssge', 'property_types', 'house'));
        $this->assertSame(2, PortalTables::id('myhome', 'property_types', 'house'));
        $this->assertSame(453, PortalTables::id('ssge', 'building_statuses', 'old_building'));
        $this->assertSame(95, PortalTables::id('ssge', 'cities', 'tbilisi'));
        $this->assertSame(96, PortalTables::id('ssge', 'cities', 'batumi'));
        $this->assertSame(2, PortalTables::id('myhome', 'currencies', 'USD'));
    }

    public function test_missing_slug_gives_null_not_a_guess(): void
    {
        $this->fakeCodes();

        $this->assertNull(PortalTables::id('myhome', 'conditions', 'no_such_slug'));
        $this->assertNull(PortalTables::id('ssge', 'no_such_table', 'x'));
        $this->assertNull(PortalTables::id('myhome', 'deal_types', null));
    }

    public function test_amenity_code_is_a_string_so_id_is_null(): void
    {
        $this->fakeCodes();
        $table = RealEstateFake::portalCodes()['data']['ss_ge']['amenities'];
        if ($table === []) {
            $this->markTestSkipped('в снимке нет удобств ss.ge');
        }

        $this->assertNull(PortalTables::id('ssge', 'amenities', (string) array_key_first($table)));
    }

    public function test_reverse_lookup_by_portal_id(): void
    {
        $this->fakeCodes();

        $this->assertSame('USD', PortalTables::slug('ssge', 'currencies', 2));
        $this->assertSame('GEL', PortalTables::slug('myhome', 'currencies', '1'));
        $this->assertNull(PortalTables::slug('ssge', 'currencies', 999));
        $this->assertNull(PortalTables::slug('ssge', 'currencies', 'abc'));
        $this->assertNull(PortalTables::slug('ssge', 'currencies', null));
    }

    public function test_answer_is_cached_for_an_hour(): void
    {
        $this->fakeCodes();

        PortalTables::id('ssge', 'deal_types', 'sale');
        PortalTables::id('myhome', 'deal_types', 'rent');

        Http::assertSentCount(1);
    }

    public function test_real_estate_down_uses_the_last_good_answer(): void
    {
        $this->fakeCodes();
        $this->assertSame(4, PortalTables::id('ssge', 'deal_types', 'sale'));
        Cache::forget('real-estate:portal-codes'); // свежий час прошёл, неделя — нет
        $this->fakeHttp(Http::response(['error' => ['code' => 'boom']], 500));
        $log = Log::spy();

        $this->assertSame(4, PortalTables::id('ssge', 'deal_types', 'sale'));
        $log->shouldHaveReceived('warning')->once();
    }

    public function test_malformed_answer_is_not_cached_and_falls_back(): void
    {
        $this->fakeCodes();
        PortalTables::id('ssge', 'deal_types', 'sale');
        Cache::forget('real-estate:portal-codes');
        $this->fakeHttp(Http::response(['data' => ['myhome_ge' => ['deal_types' => 'oops']]]));

        $this->assertSame(4, PortalTables::id('ssge', 'deal_types', 'sale'));
        // Кривой ответ не кешируется; на минуту кладётся последний годный, чтобы не дёргать Real Estate на каждом вызове.
        $this->assertSame(4, Cache::get('real-estate:portal-codes')['ss_ge']['deal_types']['sale']);
    }

    public function test_answer_without_deal_or_property_types_is_not_good(): void
    {
        $this->fakeCodes();
        PortalTables::id('ssge', 'deal_types', 'sale');
        Cache::forget('real-estate:portal-codes');
        $this->fakeHttp(Http::response(['data' => ['myhome_ge' => ['deal_types' => []], 'ss_ge' => ['deal_types' => []]]]));

        $this->assertSame(4, PortalTables::id('ssge', 'deal_types', 'sale'));
        $this->assertSame(4, Cache::get('real-estate:portal-codes:last')['ss_ge']['deal_types']['sale']);
    }

    public function test_real_estate_down_without_last_good_answer_throws(): void
    {
        Http::fake(['*/dictionaries/portal-codes' => Http::response('', 502)]);

        $this->expectException(RealEstateException::class);

        app(RealEstateClient::class)->portalCodes();
    }

    public function test_malformed_answer_without_last_good_answer_throws_and_is_not_cached(): void
    {
        Http::fake(['*/dictionaries/portal-codes' => Http::response(['data' => ['ss_ge' => []]])]);

        try {
            PortalTables::id('ssge', 'deal_types', 'sale');
            $this->fail('нет исключения');
        } catch (RealEstateException) {
            $this->assertNull(Cache::get('real-estate:portal-codes'));
            $this->assertNull(Cache::get('real-estate:portal-codes:last'));
        }
    }
}
