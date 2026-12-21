<?php

namespace Tests\Feature\Portals;

use App\Models\User;
use App\Portals\DraftBuilder;
use App\Portals\Exceptions\PortalRejected;
use App\Portals\ListingDraft;
use App\Portals\MyHome\MyHomeMapper;
use App\Portals\Portal;
use App\Portals\PublishRequirements;
use App\Portals\SsGe\SsGeMapper;
use App\RealEstate\Listing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RealEstateFake;
use Tests\TestCase;

/** 21.12.2026: у коммерции оба сайта требуют вид помещения; у MyHome он лежит в status_id вместо статуса здания. */
class CommercialPublishTest extends TestCase
{
    use RefreshDatabase;

    /** @param  array<string, mixed>  $o */
    private function draft(array $o = []): ListingDraft
    {
        return ListingDraft::fromArray($o + [
            'dealType' => 'sale', 'propertyType' => 'commercial', 'city' => 'tbilisi', 'lat' => 41.7, 'lng' => 44.8,
            'areaTotal' => 65.0, 'condition' => 'newly_renovated', 'buildingStatus' => 'new_building', 'commercialType' => 'trade',
            'priceGel' => 2332.0, 'priceUsd' => 900.0, 'currency' => 'GEL', 'description' => 'x',
            'contactName' => 'Agent Nino', 'contactPhone' => '555000111',
        ]);
    }

    public function test_myhome_commercial_sends_the_kind_as_status_id(): void
    {
        $this->assertSame('9', (new MyHomeMapper)->toFormFields($this->draft(), [])['status_id']);
        $this->assertSame('2', (new MyHomeMapper)->toFormFields($this->draft(['propertyType' => 'apartment']), [])['status_id']);
    }

    public function test_ssge_commercial_sends_the_kind_and_the_building_status(): void
    {
        $body = (new SsGeMapper)->toDraftBody($this->draft());
        $this->assertSame([22, 2], [$body['commercialRealEstateType'], $body['status']]);

        $this->assertArrayNotHasKey('commercialRealEstateType', (new SsGeMapper)->toDraftBody($this->draft(['propertyType' => 'apartment'])));
    }

    public function test_missing_fields_of_commercial(): void
    {
        $bare = $this->draft(['commercialType' => null, 'buildingStatus' => null]);

        $this->assertSame(['commercial_type'], (new MyHomeMapper)->missingForPublish($bare));
        $this->assertSame(['commercial_type', 'building_status'], (new SsGeMapper)->missingForPublish($bare));
        $this->assertSame([], (new MyHomeMapper)->missingForPublish($this->draft(['buildingStatus' => null])));
        $this->assertSame([], (new SsGeMapper)->missingForPublish($this->draft()));
    }

    /** ss.ge не знает автомойку: похожий вид не подставляем, агент выбирает сам. */
    public function test_kind_unknown_to_the_site_is_missing_not_guessed(): void
    {
        $wash = $this->draft(['commercialType' => 'car_wash']);

        $this->assertSame(['commercial_type'], (new SsGeMapper)->missingForPublish($wash));
        $this->assertSame([], (new MyHomeMapper)->missingForPublish($wash));
    }

    public function test_myhome_needs_building_status_for_housing_and_ssge_does_not(): void
    {
        $flat = $this->draft(['propertyType' => 'apartment', 'buildingStatus' => null]);

        $this->assertSame(['building_status'], (new MyHomeMapper)->missingForPublish($flat));
        $this->assertSame([], (new SsGeMapper)->missingForPublish($flat));
    }

    public function test_land_is_refused_on_both_sites(): void
    {
        foreach ([[Portal::MyHome, new MyHomeMapper], [Portal::SsGe, new SsGeMapper]] as [$portal, $mapper]) {
            $this->assertSame('gshome.portals.errors.land_in_cabinet', PublishRequirements::closed($portal, 'land'));
            try {
                $mapper->assertCompleteForPublish($this->draft(['propertyType' => 'land']));
                $this->fail('PortalRejected expected');
            } catch (PortalRejected $e) {
                $this->assertSame('gshome.portals.errors.land_in_cabinet', $e->errorCode()['key'] ?? null);
            }
        }
    }

    public function test_commercial_is_closed_until_real_estate_has_the_codes(): void
    {
        $this->assertNull(PublishRequirements::closed(Portal::SsGe, 'commercial'));
        RealEstateFake::seedPortalCodesWithoutCommercial();

        $this->assertSame('gshome.portals.errors.commercial_not_ready', PublishRequirements::closed(Portal::SsGe, 'commercial'));
        $this->assertNull(PublishRequirements::closed(Portal::SsGe, 'apartment'));
        $this->expectException(PortalRejected::class);
        (new MyHomeMapper)->assertCompleteForPublish($this->draft());
    }

    public function test_builder_takes_the_kind_and_keeps_the_agents_choice(): void
    {
        RealEstateFake::configure();
        RealEstateFake::fake();
        $agent = User::factory()->create();
        $listing = Listing::fromApi(RealEstateFake::listing([
            'property_type' => ['id' => 3, 'slug' => 'commercial', 'title' => 'x'], 'commercial_type_slug' => 'trade', 'building_status_slug' => null,
        ]), 'ru');
        $builder = app(DraftBuilder::class);

        $draft = $builder->build($listing, $agent);
        $this->assertSame('trade', $draft->commercialType);

        $ours = ['commercialType' => 'office', 'buildingStatus' => 'old_building'] + $draft->toArray();
        $kept = $builder->rebuild($listing, $agent, ['agentEdited' => ['commercialType', 'buildingStatus']] + $ours);
        $this->assertSame(['office', 'old_building'], [$kept->commercialType, $kept->buildingStatus]);
        $fresh = $builder->rebuild($listing, $agent, ['agentEdited' => []] + $ours);
        $this->assertSame(['trade', null], [$fresh->commercialType, $fresh->buildingStatus]);
    }
}
