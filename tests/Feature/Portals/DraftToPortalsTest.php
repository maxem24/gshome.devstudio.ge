<?php

namespace Tests\Feature\Portals;

use App\Models\Phone;
use App\Models\PortalAccount;
use App\Models\User;
use App\Portals\DraftBuilder;
use App\Portals\MyHome\MyHomeMapper;
use App\Portals\PhotoFetcher;
use App\Portals\Portal;
use App\Portals\PortalClients;
use App\Portals\SsGe\SsGeMapper;
use App\RealEstate\Listing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Support\RealEstateFake;
use Tests\TestCase;

/** Сквозь всю цепочку: объявление Real Estate → DraftBuilder → тела запросов порталов. */
class DraftToPortalsTest extends TestCase
{
    use RefreshDatabase;

    private function agent(): User
    {
        $agent = User::factory()->teamLead()->create(['name' => 'Агент Нино']);
        Phone::factory()->heldBy($agent)->create(['number' => '+995555000111']);

        return $agent;
    }

    /** Город приходит из Real Estate названием («Тбилиси»), а в порталы уходит id из таблиц. */
    public function test_real_estate_city_title_reaches_both_portals_as_id(): void
    {
        $agent = $this->agent();
        $sale = (new DraftBuilder)->build(Listing::fromApi(RealEstateFake::listing(), 'ru'), $agent);
        $this->assertSame('Тбилиси', Listing::fromApi(RealEstateFake::listing(), 'ru')->city, 'precondition');

        $fields = (new MyHomeMapper)->toFormFields($sale, []);
        $this->assertSame('1', $fields['city_id']);

        // На ss.ge проходит только аренда (id продажи не снят).
        $rent = (new DraftBuilder)->build(Listing::fromApi(RealEstateFake::listing(['deal_type' => ['slug' => 'rent']]), 'ru'), $agent);
        $this->assertSame(95, (new SsGeMapper)->toDraftBody($rent)['cityId']);

        $this->app->instance(PhotoFetcher::class, new PhotoFetcher(fn () => ['93.184.216.34']));
        $account = PortalAccount::factory()->for(User::factory())->portal(Portal::SsGe)->create();
        Cache::put('portals:ssge:token:'.$account->id.':1', 'FAKE.SS.TOKEN', 600);
        $fx = fn (string $name) => json_decode((string) file_get_contents(base_path("tests/Fixtures/portals/ssge/{$name}.json")), true);
        Http::fake([
            're.test/*' => Http::response('JPEGBYTES', 200, ['Content-Type' => 'image/jpeg']),
            'api-gateway.ss.ge/v1/RealEstate/get-draft' => Http::sequence()->push($fx('get-draft-empty'), 500)->whenEmpty(Http::response($fx('get-draft-ours'))),
            'api-gateway.ss.ge/v1/Account/profile' => Http::response(['id' => 1]),
            'api-gateway.ss.ge/v1/RealEstate/create-draft' => Http::response($fx('create-draft')),
            'api-gateway.ss.ge/v1/RealEstate/upload-image' => Http::response($fx('upload-image')),
            'api-gateway.ss.ge/v1/PaidService/create-application' => Http::response($fx('create-application')),
        ]);

        PortalClients::for(Portal::SsGe, $account)->publish($rent);

        $create = Http::recorded(fn (Request $r) => str_contains($r->url(), 'create-application'))->values()[0][0];
        $body = json_decode($create->body(), true);
        $this->assertSame(95, $body['application']['cityId']);
        $this->assertSame(95, $body['paidServices']['items'][0]['cityId']);
    }
}
