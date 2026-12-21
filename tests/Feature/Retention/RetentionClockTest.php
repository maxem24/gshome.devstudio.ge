<?php

namespace Tests\Feature\Retention;

use App\Crm\ClientLookup;
use App\Crm\Deals;
use App\Crm\Exclusives;
use App\Crm\Journal;
use App\Crm\Pins;
use App\Crm\Viewings;
use App\Enums\ClientTag;
use App\Enums\Direction;
use App\Enums\ViewingOutcome;
use App\Models\Client;
use App\Models\Company;
use App\Models\Deal;
use App\Models\ListingPin;
use App\Models\User;
use App\Models\Viewing;
use App\RealEstate\Listing;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\RealEstateFake;
use Tests\TestCase;

class RetentionClockTest extends TestCase
{
    use RefreshDatabase;

    private User $lead;

    private User $nino;

    private User $giorgi;

    private ListingPin $pin;

    private Client $client;

    private Deal $deal;

    private Viewing $viewing;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00', 'Asia/Tbilisi'));
        $this->lead = User::factory()->teamLead(Company::factory()->create(), Direction::Rent)->create();
        $this->nino = User::factory()->agent($this->lead)->create();
        $this->giorgi = User::factory()->agent($this->lead)->create();
        $listing = Listing::fromApi(RealEstateFake::listing(['id' => 41, 'deal_type' => ['id' => 2, 'slug' => 'rent', 'title' => 'rent']]), 'ru');
        $this->pin = app(Pins::class)->take($listing, $this->nino);
        $this->client = Client::factory()->create(['tags' => [ClientTag::Tenant->value]]);
        $this->deal = app(Deals::class)->open($this->pin, $this->client, $this->nino);
        $this->viewing = app(Viewings::class)->schedule($this->deal, now()->addDays(2), null, $this->nino);
    }

    /** @return array<string, array{Closure(self): void, bool, bool}> действие, участие, клиент */
    public static function actions(): array
    {
        return [
            'договор' => [fn (self $t) => app(Pins::class)->saveAgreement($t->pin, ['agreed_price' => '500', 'agreed_currency' => 'USD', 'commission_kind' => 'percent', 'commission_percent' => 50], $t->nino), true, false],
            'реестр' => [fn (self $t) => Journal::record(Journal::PIN_REGISTER_EDITED, $t->pin, [], $t->nino), true, false],
            'пожелания собственника' => [fn (self $t) => app(Pins::class)->savePreferences($t->pin, ['occupants' => ['couple']], $t->nino), true, false],
            'передача' => [fn (self $t) => app(Pins::class)->transfer($t->pin, $t->giorgi, $t->lead), true, false],
            'эксклюзив объекта' => [fn (self $t) => app(Exclusives::class)->toggleObject($t->pin, $t->nino), true, false],
            'эксклюзив клиента' => [fn (self $t) => app(Exclusives::class)->toggleClient($t->client, $t->nino), false, true],
            'правка клиента' => [fn (self $t) => Journal::record(Journal::CLIENT_UPDATED, $t->client, [], $t->nino), false, true],
            'тот же человек' => [fn (self $t) => Journal::record(Journal::CLIENT_SAME_PERSON_CONFIRMED, $t->client, [], $t->nino), false, true],
            'этап сделки' => [fn (self $t) => app(Deals::class)->moveStage($t->deal, 'viewing_scheduled', $t->nino), true, true],
            'анкета сделки' => [fn (self $t) => app(Deals::class)->updateIntake($t->deal, ['notes' => 'x'], null, null, $t->nino), true, true],
            'сделка сорвалась' => [fn (self $t) => app(Deals::class)->lose($t->deal, 'передумал', $t->nino), true, true],
            'показ перенесён' => [fn (self $t) => app(Viewings::class)->reschedule($t->viewing, now()->addDays(3), $t->nino), true, true],
            'итог показа' => [fn (self $t) => app(Viewings::class)->recordOutcome($t->viewing, ViewingOutcome::cases()[0], $t->nino), true, true],
        ];
    }

    #[DataProvider('actions')]
    public function test_a_persons_action_restarts_the_term(Closure $act, bool $pin, bool $client): void
    {
        $before = now()->toIso8601String();
        $this->travelTo(CarbonImmutable::parse('2026-12-21 21:30', 'Asia/Tbilisi'));
        $act($this);

        $now = now()->toIso8601String();
        $this->assertSame($pin ? $now : $before, $this->pin->fresh()?->retention_touched_at?->toIso8601String());
        $this->assertSame($client ? $now : $before, $this->client->fresh()?->retention_touched_at?->toIso8601String());
        if ($client) {
            $this->assertSame($this->nino->id, $this->client->fresh()?->retention_touched_by);
        }
    }

    public function test_creating_a_client_starts_the_term(): void
    {
        $match = ClientLookup::match('+995555111222', 'Анна', null);
        $created = ClientLookup::create($match, ['first_name' => 'Анна'], $this->nino);

        $this->assertSame(now()->toIso8601String(), $created->fresh()?->retention_touched_at?->toIso8601String());
    }

    public function test_opening_a_card_refreshing_and_system_events_do_not_touch(): void
    {
        $before = now()->toIso8601String();
        $this->travel(5)->days();
        Journal::record(Journal::LISTING_VIEWED, null, ['listing_id' => 41], $this->nino);
        Journal::record(Journal::LISTING_REFRESH_STARTED, null, ['listing_id' => 41], $this->nino);
        Journal::record(Journal::LEASE_EXPIRING, $this->deal, [], null);
        Journal::record(Journal::CLIENT_UPDATED, $this->client, [], null);

        $this->assertSame($before, $this->pin->fresh()?->retention_touched_at?->toIso8601String());
        $this->assertSame($before, $this->client->fresh()?->retention_touched_at?->toIso8601String());
    }

    public function test_unchanged_preferences_do_not_touch(): void
    {
        app(Pins::class)->savePreferences($this->pin, ['occupants' => ['couple']], $this->nino);
        $before = now()->toIso8601String();
        $this->travel(5)->days();
        app(Pins::class)->savePreferences($this->pin->refresh(), ['occupants' => ['couple']], $this->nino);

        $this->assertSame($before, $this->pin->fresh()?->retention_touched_at?->toIso8601String());
    }

    public function test_the_stale_date_is_not_changed_by_a_register_edit(): void
    {
        $before = $this->pin->fresh()?->last_activity_at?->toIso8601String();
        $this->travel(5)->days();
        Journal::record(Journal::PIN_REGISTER_EDITED, $this->pin, [], $this->nino);

        $this->assertSame($before, $this->pin->fresh()?->last_activity_at?->toIso8601String());
    }
}
