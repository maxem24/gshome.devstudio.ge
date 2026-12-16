<?php

namespace Tests\Feature\Crm;

use App\Crm\Agenda;
use App\Crm\AgendaItem;
use App\Crm\Deals;
use App\Crm\Exceptions\CrmForbidden;
use App\Crm\Exclusives;
use App\Crm\Lease;
use App\Crm\Pins;
use App\Enums\Direction;
use App\Filament\Pages\MyObjects;
use App\Models\Client;
use App\Models\Company;
use App\Models\Deal;
use App\Models\ListingObject;
use App\Models\User;
use App\RealEstate\Listing;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Tests\Support\RealEstateFake;
use Tests\TestCase;

/** Испытательный срок эксклюзива после сданной аренды (решение 17.12.2026). */
class ExclusiveProbationTest extends TestCase
{
    use RefreshDatabase;

    private User $lead;

    private User $nino;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-17 12:00:00');
        $this->lead = User::factory()->teamLead(Company::factory()->create(), Direction::Rent)->create();
        $this->nino = User::factory()->agent($this->lead)->create();
    }

    private function wonDeal(bool $rent = true): Deal
    {
        $listing = Listing::fromApi(RealEstateFake::listing([
            'id' => 61,
            'deal_type' => $rent ? ['id' => 2, 'slug' => 'rent', 'title' => 'rent'] : ['id' => 1, 'slug' => 'sale', 'title' => 'sale'],
        ]), 'ru');
        $agent = $rent ? $this->nino : User::factory()->agent(User::factory()->teamLead(Company::factory()->create(), Direction::Sale)->create())->create();
        $deal = app(Deals::class)->open(app(Pins::class)->take($listing, $agent), Client::factory()->create(), $agent);
        app(Deals::class)->win($deal, '300', 'USD', $agent, null, $rent ? Lease::fromTerm(CarbonImmutable::parse('2026-12-01'), '1y', null) : null);

        return $deal->fresh();
    }

    public function test_rent_win_puts_tenant_and_object_on_probation_until_lease_end(): void
    {
        $deal = $this->wonDeal();
        $end = $deal->lease_ends_on?->toDateString();

        $this->assertSame($end, Client::query()->find($deal->client_id)?->probation_until?->toDateString());
        $this->assertSame($end, ListingObject::query()->find($deal->pin->object_id)?->probation_until?->toDateString());
        $this->assertNull(Client::query()->find($deal->client_id)?->exclusive_at);
    }

    public function test_sale_win_starts_no_probation(): void
    {
        $deal = $this->wonDeal(rent: false);

        $this->assertNull(Client::query()->find($deal->client_id)?->probation_until);
    }

    public function test_each_side_is_decided_separately_by_deal_agent(): void
    {
        $deal = $this->wonDeal();
        app(Exclusives::class)->decideProbation($deal, 'client', true, $this->nino);
        app(Exclusives::class)->decideProbation($deal, 'object', false, $this->lead);

        $client = Client::query()->findOrFail($deal->client_id);
        $object = ListingObject::query()->findOrFail($deal->pin->object_id);
        $this->assertNotNull($client->exclusive_at);
        $this->assertNull($client->probation_until);
        $this->assertNull($object->exclusive_at);
        $this->assertNull($object->probation_until);

        $this->expectException(CrmForbidden::class);
        app(Exclusives::class)->decideProbation($deal, 'client', true, $this->nino);
    }

    public function test_stranger_cannot_decide(): void
    {
        $deal = $this->wonDeal();
        $other = User::factory()->agent(User::factory()->teamLead(Company::factory()->create(), Direction::Rent)->create())->create();

        $this->expectException(CrmForbidden::class);
        app(Exclusives::class)->decideProbation($deal, 'client', true, $other);
    }

    public function test_lease_change_moves_probation_end(): void
    {
        $deal = $this->wonDeal();
        app(Deals::class)->updateLease($deal, Lease::fromTerm(CarbonImmutable::parse('2026-12-01'), '6m', null), $this->nino);

        $this->assertSame('2027-06-01', Client::query()->find($deal->client_id)?->probation_until?->toDateString());
        $this->assertSame('2027-06-01', ListingObject::query()->find($deal->pin->object_id)?->probation_until?->toDateString());
    }

    public function test_agenda_reminds_after_lease_end_until_decided(): void
    {
        $deal = $this->wonDeal();
        $this->assertCount(0, $this->reminders());

        Carbon::setTestNow($deal->lease_ends_on?->copy()->addDay());
        $this->assertCount(1, $this->reminders());

        app(Exclusives::class)->decideProbation($deal, 'client', false, $this->nino);
        $this->assertCount(1, $this->reminders());
        app(Exclusives::class)->decideProbation($deal, 'object', true, $this->nino);
        $this->assertCount(0, $this->reminders());
    }

    /** @return Collection<int, AgendaItem> */
    private function reminders(): Collection
    {
        return app(Agenda::class)->for($this->nino)->where('type', 'probation');
    }

    public function test_rented_object_on_probation_is_listed_in_exclusive_section(): void
    {
        $this->wonDeal();
        $this->actingAs($this->nino);

        $page = new MyObjects;
        $page->exclusive = true;
        $page->probation = true;
        $this->assertCount(1, $page->rows()['rows']);
        $page->probation = false;
        $this->assertCount(0, $page->rows()['rows']);
    }
}
