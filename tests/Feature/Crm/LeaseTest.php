<?php

namespace Tests\Feature\Crm;

use App\Crm\Agenda;
use App\Crm\Deals;
use App\Crm\Exceptions\CrmForbidden;
use App\Crm\Journal;
use App\Crm\Lease;
use App\Crm\Pins;
use App\Enums\Direction;
use App\Models\Client;
use App\Models\Company;
use App\Models\Deal;
use App\Models\User;
use App\RealEstate\Listing;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\RealEstateFake;
use Tests\TestCase;

class LeaseTest extends TestCase
{
    use RefreshDatabase;

    private User $lead;

    private User $nino;

    private User $seller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lead = User::factory()->teamLead(Company::factory()->create(), Direction::Rent)->create();
        $this->nino = User::factory()->agent($this->lead)->create();
        $this->seller = User::factory()->agent(User::factory()->teamLead(Company::factory()->create(), Direction::Sale)->create())->create();
    }

    private function deal(bool $rent = true, int $id = 61, ?User $agent = null): Deal
    {
        $listing = Listing::fromApi(RealEstateFake::listing([
            'id' => $id,
            'deal_type' => $rent ? ['id' => 2, 'slug' => 'rent', 'title' => 'rent'] : ['id' => 1, 'slug' => 'sale', 'title' => 'sale'],
        ]), 'ru');
        $agent ??= $rent ? $this->nino : $this->seller;
        $pin = app(Pins::class)->take($listing, $agent);

        return app(Deals::class)->open($pin, Client::factory()->create(), $agent);
    }

    private function lease(): Lease
    {
        return Lease::fromTerm(CarbonImmutable::parse('2026-12-01'), '1y', null);
    }

    public function test_rent_win_requires_lease(): void
    {
        $deal = $this->deal();

        try {
            app(Deals::class)->win($deal, '300', 'USD', $this->nino);
            $this->fail('Rent was won without a lease.');
        } catch (CrmForbidden) {
        }
        $this->assertTrue($deal->fresh()->isOpen());

        app(Deals::class)->win($deal, '300', 'USD', $this->nino, null, $this->lease());

        $fresh = $deal->fresh();
        $this->assertSame('2026-12-01', $fresh->lease_starts_on->toDateString());
        $this->assertSame('2027-12-01', $fresh->lease_ends_on->toDateString());
        $won = Activity::query()->where('event', Journal::DEAL_WON)->firstOrFail();
        $this->assertSame('2027-12-01', $won->properties['lease_ends_on']);
    }

    public function test_sale_win_rejects_lease(): void
    {
        $deal = $this->deal(false, 62);

        try {
            app(Deals::class)->win($deal, '300', 'USD', $this->seller, null, $this->lease());
            $this->fail('Sale was won with a lease.');
        } catch (CrmForbidden) {
        }
        $this->assertTrue($deal->fresh()->isOpen());

        app(Deals::class)->win($deal, '300', 'USD', $this->seller);
        $this->assertNull($deal->fresh()->lease_starts_on);
    }

    public function test_term_6m_1y_other(): void
    {
        $start = CarbonImmutable::parse('2026-08-31 15:00');

        $this->assertSame('2027-02-28', Lease::fromTerm($start, '6m', null)->endsOn->toDateString());
        $this->assertSame('2027-08-31', Lease::fromTerm($start, '1y', null)->endsOn->toDateString());
        $this->assertSame('2026-09-15', Lease::fromTerm($start, 'other', CarbonImmutable::parse('2026-09-15'))->endsOn->toDateString());

        foreach ([['other', null], ['other', $start], ['other', $start->subDay()], ['2y', null]] as [$term, $end]) {
            try {
                Lease::fromTerm($start, $term, $end);
                $this->fail("Accepted term {$term}.");
            } catch (CrmForbidden) {
            }
        }
    }

    public function test_check_constraints(): void
    {
        $deal = $this->deal();
        $rejected = 0;

        foreach ([
            ['lease_starts_on' => '2026-12-01', 'lease_ends_on' => '2026-12-01'],
            ['lease_starts_on' => '2026-12-01', 'lease_ends_on' => '2026-11-01'],
            ['lease_starts_on' => '2026-12-01', 'lease_ends_on' => null],
            ['lease_starts_on' => null, 'lease_ends_on' => '2026-12-01'],
        ] as $dates) {
            try {
                // Savepoint: в Postgres сбойный запрос иначе обрывает всю транзакцию теста (25P02).
                DB::transaction(fn () => DB::table('deals')->where('id', $deal->id)->update($dates));
                $this->fail('Database accepted '.json_encode($dates));
            } catch (QueryException $e) {
                $this->assertSame('23514', $e->getCode(), json_encode($dates));
                $this->assertMatchesRegularExpression('/deals_lease_dates_(order|pair)/', $e->getMessage());
                $rejected++;
            }
        }
        $this->assertSame(4, $rejected);

        // Транзакция жива, а корректные даты проходят.
        DB::table('deals')->where('id', $deal->id)->update(['lease_starts_on' => '2026-12-01', 'lease_ends_on' => '2026-12-02']);
        $this->assertSame('2026-12-02', $deal->fresh()->lease_ends_on->toDateString());
    }

    public function test_update_lease_by_agent_and_lead_only(): void
    {
        $deal = $this->deal();
        app(Deals::class)->win($deal, '300', 'USD', $this->nino, null, $this->lease());
        $new = Lease::fromTerm(CarbonImmutable::parse('2026-12-10'), '6m', null);

        $stranger = User::factory()->agent(User::factory()->teamLead(Company::factory()->create(), Direction::Rent)->create())->create();
        try {
            app(Deals::class)->updateLease($deal, $new, $stranger);
            $this->fail('A stranger changed the lease.');
        } catch (CrmForbidden) {
        }
        $this->assertSame('2027-12-01', $deal->fresh()->lease_ends_on->toDateString());

        app(Deals::class)->updateLease($deal, $new, $this->lead);
        $this->assertSame('2027-06-10', $deal->fresh()->lease_ends_on->toDateString());

        app(Deals::class)->updateLease($deal, $this->lease(), $this->nino);
        $this->assertSame('2027-12-01', $deal->fresh()->lease_ends_on->toDateString());

        $log = Activity::query()->where('event', Journal::DEAL_LEASE_CHANGED)->orderBy('id')->get();
        $this->assertCount(2, $log);
        $this->assertSame(['2026-12-01', '2027-12-01'], $log[0]->properties['from']);
        $this->assertSame(['2026-12-10', '2027-06-10'], $log[0]->properties['to']);
        $this->assertNotContains(Journal::DEAL_LEASE_CHANGED, Journal::FEED_EVENTS);
    }

    public function test_update_lease_only_for_won_rent(): void
    {
        $open = $this->deal();
        $sale = $this->deal(false, 63);
        app(Deals::class)->win($sale, '300', 'USD', $this->seller);

        foreach ([$open, $sale] as $deal) {
            try {
                app(Deals::class)->updateLease($deal, $this->lease(), $deal->agent);
                $this->fail('Lease changed on a deal that is not a won rent.');
            } catch (CrmForbidden) {
                $this->assertNull($deal->fresh()->lease_starts_on);
            }
        }
    }

    public function test_won_rent_without_dates_in_agenda(): void
    {
        $old = $this->deal();
        app(Deals::class)->win($old, '300', 'USD', $this->nino, null, $this->lease());
        DB::table('deals')->where('id', $old->id)->update(['lease_starts_on' => null, 'lease_ends_on' => null]); // сделка до появления срока
        $withDates = $this->deal(true, 64);
        app(Deals::class)->win($withDates, '300', 'USD', $this->nino, null, $this->lease());
        $sale = $this->deal(false, 65);
        app(Deals::class)->win($sale, '300', 'USD', $this->seller);
        $this->deal(true, 66); // открытая аренда

        $items = app(Agenda::class)->for($this->nino);

        $this->assertSame([['lease', $old->id]], $items->map(fn ($i) => [$i->type, $i->id])->all());
        $this->assertCount(0, app(Agenda::class)->for($this->lead));

        app(Deals::class)->updateLease($old, $this->lease(), $this->nino);
        $this->assertCount(0, app(Agenda::class)->for($this->nino));
    }
}
