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
use Livewire\Livewire;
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

    /** Объявление с копией в группе; копию API помечает «собственник» и «похоже на 70 %». */
    private function withCopy(string $source, string $url, bool $mainIsOwner = false): Listing
    {
        return Listing::fromApi(RealEstateFake::listing([
            'id' => 500, 'source' => 'ss_ge', 'external_id' => '37791138',
            'seller' => ['is_owner' => $mainIsOwner, 'is_agency' => ! $mainIsOwner, 'agency_name' => null],
            'cluster' => ['id' => 5, 'listings_count' => 2, 'phones_e164' => [], 'listings' => [[
                'id' => 41, 'source' => $source, 'source_url' => $url, 'seller' => ['is_owner' => true, 'is_agency' => false, 'agency_name' => null],
                'match' => ['type' => 'soft', 'confidence' => 70, 'missing' => [], 'evidence' => [], 'explanation' => 'Склеено на 70 %'],
            ]]],
        ]), 'ru');
    }

    public function test_copy_with_our_number_is_ours_on_both_portals(): void
    {
        $service = app(OwnedListings::class);
        $ss = $this->publication(Portal::SsGe, '37793120');
        $myhome = $this->publication(Portal::MyHome, '27142587');

        $found = $service->withCopies([$this->withCopy('ss_ge', 'https://home.ss.ge/ka/udzravi-qoneba/bina-37793120')], $this->agent);
        $this->assertTrue($ss->is($found['ssge|37793120']));
        $found = $service->withCopies([$this->withCopy('myhome_ge', 'https://www.myhome.ge/pr/27142587/')], $this->agent);
        $this->assertTrue($myhome->is($found['myhome|27142587']));
        // Тот же номер на другой площадке — чужое объявление.
        $this->assertSame([], $service->withCopies([$this->withCopy('myhome_ge', 'https://www.myhome.ge/pr/37793120/')], $this->agent));
    }

    public function test_our_copy_marked_as_owner_does_not_make_the_object_an_owners_one(): void
    {
        $service = app(OwnedListings::class);
        $url = 'https://home.ss.ge/ka/udzravi-qoneba/bina-37793120';
        $this->assertTrue($service->fromOwner($this->withCopy('ss_ge', $url)));

        $this->publication(Portal::SsGe, '37793120');

        $this->assertFalse($service->fromOwner($this->withCopy('ss_ge', $url)));
        $this->assertTrue($service->fromOwner($this->withCopy('ss_ge', $url, mainIsOwner: true)));
    }

    public function test_card_shows_our_copy_as_ours_without_similarity(): void
    {
        $url = 'https://home.ss.ge/ka/udzravi-qoneba/bina-37793120';
        $raw = RealEstateFake::listing([
            'id' => 13, 'source' => 'ss_ge', 'external_id' => '37791138', 'deal_type' => ['id' => 2, 'slug' => 'rent', 'title' => 'rent'],
            'cluster' => ['id' => 5, 'listings_count' => 2, 'phones_e164' => [], 'listings' => [[
                'id' => 41, 'source' => 'ss_ge', 'source_url' => $url, 'seller' => ['is_owner' => true, 'is_agency' => false, 'agency_name' => null],
                'match' => ['type' => 'soft', 'confidence' => 70, 'missing' => [], 'evidence' => [], 'explanation' => 'Склеено на 70 %'],
            ]]],
        ]);
        RealEstateFake::configure();
        RealEstateFake::fake(cards: [13 => $raw]);
        $this->actingAs($this->agent);

        Livewire::test(ListingView::class, ['listing' => 13])
            ->assertSet('card.cluster.0.ours', false)->assertDontSee(__('gshome.portals.ours_badge'));

        $this->publication(Portal::SsGe, '37793120');

        $page = Livewire::test(ListingView::class, ['listing' => 13])->assertSee(__('gshome.portals.ours_badge'));
        $this->assertTrue($page->get('card.cluster.0.ours'));
        $this->assertNull($page->get('card.cluster.0.soft_match'));
    }
}
