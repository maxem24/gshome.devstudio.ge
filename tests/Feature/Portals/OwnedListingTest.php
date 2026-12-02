<?php

namespace Tests\Feature\Portals;

use App\Enums\Direction;
use App\Filament\Pages\ListingView;
use App\Models\Company;
use App\Models\CompanyExchange;
use App\Models\ListingObject;
use App\Models\ListingPin;
use App\Models\PortalAccount;
use App\Models\PortalPublication;
use App\Models\User;
use App\Portals\OwnedListings;
use App\Portals\Portal;
use App\Portals\PortalAccountStatus;
use App\Portals\PublicationStatus;
use App\RealEstate\Listing;
use App\RealEstate\ListingRows;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\RealEstateFake;
use Tests\TestCase;

class OwnedListingTest extends TestCase
{
    use RefreshDatabase;

    private User $agent;

    private ListingPin $pin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agent = User::factory()->teamLead(Company::factory()->create(), Direction::Rent)->create();
        $object = ListingObject::factory()->create();
        $this->pin = ListingPin::query()->create([
            'listing_id' => $object->listing_id, 'pin_key' => $object->object_key,
            'direction' => Direction::Rent, 'user_id' => $this->agent->id, 'status' => ListingPin::ACTIVE,
            'object_id' => $object->id, 'last_activity_at' => now(),
        ]);
    }

    private function publication(Portal $portal, ?string $number, PublicationStatus $status = PublicationStatus::Published): PortalPublication
    {
        $account = PortalAccount::query()->where('user_id', $this->agent->id)->where('portal', $portal)->first()
            ?? PortalAccount::factory()->portal($portal)->status(PortalAccountStatus::Ok)->create(['user_id' => $this->agent->id]);

        return PortalPublication::query()->create([
            'listing_pin_id' => $this->pin->id, 'user_id' => $this->agent->id, 'portal_account_id' => $account->id,
            'portal' => $portal, 'status' => $status, 'external_number' => $number,
            'contact_name' => 'A', 'contact_phone' => '+995555000111', 'payload' => [],
        ]);
    }

    private function listing(string $source, string|int|null $externalId, int $id = 500): Listing
    {
        return Listing::fromApi(RealEstateFake::listing(['id' => $id, 'source' => $source, 'external_id' => $externalId]), 'ru');
    }

    public function test_myhome_pair_matches(): void
    {
        $row = $this->publication(Portal::MyHome, '12345');

        $this->assertTrue($row->is(app(OwnedListings::class)->find($this->listing('myhome_ge', '12345'), $this->agent)));
    }

    public function test_ssge_pair_matches_with_integer_external_id(): void
    {
        $row = $this->publication(Portal::SsGe, '777');

        $this->assertTrue($row->is(app(OwnedListings::class)->find($this->listing('ss_ge', 777), $this->agent)));
    }

    public function test_same_number_on_other_portal_does_not_match(): void
    {
        $this->publication(Portal::MyHome, '12345');

        $this->assertNull(app(OwnedListings::class)->find($this->listing('ss_ge', '12345'), $this->agent));
    }

    public function test_unknown_source_and_missing_external_id_do_not_match(): void
    {
        $this->publication(Portal::MyHome, '12345');

        $this->assertNull(app(OwnedListings::class)->find($this->listing('other_ge', '12345'), $this->agent));
        $this->assertNull(app(OwnedListings::class)->find($this->listing('myhome_ge', null), $this->agent));
    }

    public function test_removed_failed_and_draft_publications_do_not_match(): void
    {
        foreach ([PublicationStatus::Removed, PublicationStatus::Failed, PublicationStatus::Draft] as $status) {
            $this->publication(Portal::MyHome, '12345', $status);
        }

        $this->assertNull(app(OwnedListings::class)->find($this->listing('myhome_ge', '12345'), $this->agent));
    }

    public function test_unknown_status_matches(): void
    {
        $row = $this->publication(Portal::MyHome, '12345', PublicationStatus::Unknown);

        $this->assertTrue($row->is(app(OwnedListings::class)->find($this->listing('myhome_ge', '12345'), $this->agent)));
    }

    public function test_batch_uses_one_query_and_keys_by_listing_id(): void
    {
        $row = $this->publication(Portal::MyHome, '12345');
        $listings = [$this->listing('myhome_ge', '12345', 1), $this->listing('myhome_ge', '999', 2), $this->listing('ss_ge', '12345', 3)];

        DB::enableQueryLog();
        $found = app(OwnedListings::class)->forListings($listings, $this->agent);
        $queries = count(DB::getQueryLog());

        $this->assertSame([1], array_keys($found));
        $this->assertTrue($row->is($found[1]));
        $this->assertSame(4, $queries, 'партнёры по обмену + компании + публикации + их объекты, не по запросу на объявление');
        $this->assertSame([], app(OwnedListings::class)->forListings([], $this->agent));
    }

    public function test_listing_rows_carry_link_to_our_pin_object(): void
    {
        $this->publication(Portal::MyHome, '12345');

        $rows = ListingRows::build($this->agent, [$this->listing('myhome_ge', '12345', 1), $this->listing('myhome_ge', '55', 2)]);

        $this->assertSame(ListingView::getUrl(['listing' => $this->pin->listing_id]), $rows[1]['ours_url']);
        $this->assertNull($rows[2]['ours_url']);
    }

    private function viewerIn(Company $company): User
    {
        return User::factory()->teamLead($company, Direction::Rent)->create();
    }

    public function test_visibility_follows_company_exchange_and_owner(): void
    {
        $row = $this->publication(Portal::MyHome, '12345');
        $listing = $this->listing('myhome_ge', '12345');
        $own = $this->agent->company;
        $partner = Company::factory()->create();
        $stranger = Company::factory()->create();
        CompanyExchange::create(['company_a_id' => $own->id, 'company_b_id' => $partner->id, 'enabled' => true]);
        $service = app(OwnedListings::class);

        $this->assertTrue($row->is($service->find($listing, $this->viewerIn($own))));
        $this->assertTrue($row->is($service->find($listing, $this->viewerIn($partner))));
        $this->assertNull($service->find($listing, $this->viewerIn($stranger)));
        $this->assertTrue($row->is($service->find($listing, User::factory()->owner()->create())));
        $this->assertNull(ListingRows::build($this->viewerIn($stranger), [$listing])[500]['ours_url']);
    }
}
