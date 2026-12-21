<?php

namespace Tests\Feature\Retention;

use App\Crm\Deals;
use App\Crm\Pins;
use App\Crm\Viewings;
use App\Enums\ClientTag;
use App\Enums\DealStatus;
use App\Enums\Direction;
use App\Enums\ViewingOutcome;
use App\Models\Client;
use App\Models\Company;
use App\Models\ListingPin;
use App\Models\User;
use App\RealEstate\Listing;
use App\Retention\RetentionMode;
use App\Retention\RetentionPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\RealEstateFake;
use Tests\TestCase;

class RetentionPolicyTest extends TestCase
{
    use RefreshDatabase;

    private User $nino;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo($this->at('2026-12-21 21:30'));
        $lead = User::factory()->teamLead(Company::factory()->create(), Direction::Rent)->create();
        $this->nino = User::factory()->agent($lead)->create();
    }

    private function at(string $time): CarbonImmutable
    {
        return CarbonImmutable::parse($time, 'Asia/Tbilisi');
    }

    private function pin(): ListingPin
    {
        return app(Pins::class)->take(Listing::fromApi(RealEstateFake::listing(['id' => 41, 'deal_type' => ['id' => 2, 'slug' => 'rent', 'title' => 'rent']]), 'ru'), $this->nino)->refresh();
    }

    /** @param  list<ClientTag>  $tags */
    private function client(array $tags): Client
    {
        return Client::factory()->create([
            'tags' => array_map(fn (ClientTag $t) => $t->value, $tags), 'created_by' => $this->nino->id, 'retention_touched_at' => now(),
        ])->refresh();
    }

    private function due(ListingPin|Client $record, ?CarbonImmutable $notBefore = null): ?string
    {
        return app(RetentionPolicy::class)->dueAt($record, $notBefore)?->setTimezone('Asia/Tbilisi')->format('Y-m-d H:i');
    }

    /** @return array<string, array{list<ClientTag>, ?string, bool}> */
    public static function clients(): array
    {
        return [
            'арендатор' => [[ClientTag::Tenant], '2027-01-04 21:30', false],
            'покупатель' => [[ClientTag::Buyer], '2027-01-21 21:30', false],
            'обе метки' => [[ClientTag::Tenant, ClientTag::Buyer], '2027-01-21 21:30', false],
            'арендатор и сдающий' => [[ClientTag::Tenant, ClientTag::Landlord], '2027-01-04 21:30', false],
            'только продавец' => [[ClientTag::Seller], null, false],
            'только сдающий' => [[ClientTag::Landlord], null, false],
            'без метки' => [[], '2027-01-04 21:30', true],
        ];
    }

    /** @param  list<ClientTag>  $tags */
    #[DataProvider('clients')]
    public function test_client_terms(array $tags, ?string $due, bool $needsTag): void
    {
        $client = $this->client($tags);

        $this->assertSame($due, $this->due($client));
        $this->assertSame($needsTag, app(RetentionPolicy::class)->needsTag($client));
    }

    public function test_object_term_counts_from_the_later_of_action_and_site(): void
    {
        $pin = $this->pin();
        $this->assertSame('2027-01-21 21:30', $this->due($pin));

        $pin->object?->forceFill(['site_updated_at' => $this->at('2026-12-25 09:00')])->save();
        $this->assertSame('2027-01-25 09:00', $this->due($pin->refresh()));

        $pin->object?->forceFill(['site_updated_at' => $this->at('2026-12-01 09:00')])->save();
        $this->assertSame('2027-01-21 21:30', $this->due($pin->refresh()));

        $this->assertSame('2027-02-10 00:00', $this->due($pin, $this->at('2027-01-10 00:00')));
    }

    public function test_month_does_not_overflow(): void
    {
        $this->travelTo($this->at('2027-01-31 12:00'));

        $this->assertSame('2027-02-28 12:00', $this->due($this->pin()));
    }

    public function test_deals_protect_only_while_open_or_won(): void
    {
        $pin = $this->pin();
        $client = $this->client([ClientTag::Tenant]);
        $policy = app(RetentionPolicy::class);
        $this->assertSame([], $policy->protections($pin));
        $deal = app(Deals::class)->open($pin, $client, $this->nino);

        foreach ([[DealStatus::Open, ['deal']], [DealStatus::Won, ['deal']], [DealStatus::Lost, []], [DealStatus::Unavailable, []]] as [$status, $expected]) {
            $deal->update(['status' => $status]);
            $this->assertSame($expected, $policy->protections($pin), $status->value);
            $this->assertSame($expected, $policy->protections($client), $status->value);
        }
        $deal->update(['status' => DealStatus::Open]);
        $deal->delete();
        $this->assertSame([], $policy->protections($pin));
    }

    public function test_scheduled_viewing_protects_until_it_passes(): void
    {
        $pin = $this->pin();
        $client = $this->client([ClientTag::Tenant]);
        $deal = app(Deals::class)->open($pin, $client, $this->nino);
        $viewing = app(Viewings::class)->schedule($deal, now()->addDay(), null, $this->nino);
        $policy = app(RetentionPolicy::class);

        $this->assertSame(['deal', 'viewing'], $policy->protections($pin));
        $this->assertSame(['deal', 'viewing'], $policy->protections($client));
        $viewing->update(['outcome' => ViewingOutcome::cases()[0]]);
        $this->assertSame(['deal'], $policy->protections($pin));
        $viewing->update(['outcome' => null]);
        $this->travel(2)->days();
        $this->assertSame(['deal'], $policy->protections($pin));
    }

    public function test_agreement_and_exclusive_protect(): void
    {
        $pin = $this->pin();
        $client = $this->client([ClientTag::Tenant]);
        $policy = app(RetentionPolicy::class);

        $agreement = ['agreed_price' => '500', 'agreed_currency' => 'USD', 'commission_kind' => 'percent', 'commission_percent' => 50];
        app(Pins::class)->saveAgreement($pin, $agreement, $this->nino);
        $this->assertSame(['agreement'], $policy->protections($pin->refresh()));
        app(Pins::class)->saveAgreement($pin, [], $this->nino);
        $this->assertSame([], $policy->protections($pin->refresh()));

        foreach ([$pin->object, $client] as $owner) {
            $record = $owner instanceof Client ? $client : $pin;
            $owner?->forceFill(['exclusive_at' => now()])->save();
            $this->assertSame(['exclusive'], $policy->protections($record->refresh()));
            $owner?->forceFill(['exclusive_at' => null, 'probation_until' => now()->toDateString()])->save();
            $this->assertSame(['exclusive'], $policy->protections($record->refresh()));
            $owner?->forceFill(['probation_until' => now()->subDay()->toDateString()])->save();
            $this->assertSame([], $policy->protections($record->refresh()));
        }
    }

    /** Один человек может быть и арендатором, и собственником: стирать нельзя, пока есть вторая роль. */
    public function test_the_owner_role_protects_a_client(): void
    {
        $policy = app(RetentionPolicy::class);

        $this->assertSame(['role'], $policy->protections($this->client([ClientTag::Tenant, ClientTag::Landlord])));
        $this->assertSame(['role'], $policy->protections($this->client([ClientTag::Buyer, ClientTag::Seller])));
    }

    public function test_live_publication_protects(): void
    {
        $pin = $this->pin();
        $id = DB::table('portal_publications')->insertGetId([
            'listing_pin_id' => $pin->id, 'user_id' => $this->nino->id, 'portal' => 'myhome', 'status' => 'queued',
            'contact_name' => 'x', 'contact_phone' => 'x', 'payload' => '{}', 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach (['queued' => true, 'publishing' => true, 'published' => true, 'unknown' => true, 'draft' => false, 'failed' => false, 'removed' => false] as $status => $protects) {
            DB::table('portal_publications')->where('id', $id)->update(['status' => $status]);
            $this->assertSame($protects ? ['publication'] : [], app(RetentionPolicy::class)->protections($pin), $status);
        }
    }

    public function test_mode_is_off_by_default_and_remembers_the_day_of_switching_on(): void
    {
        $this->assertSame(RetentionMode::OFF, RetentionMode::current());
        $this->assertNull(RetentionMode::askedSince());

        $this->artisan('retention:mode', ['mode' => 'report'])->assertSuccessful();
        $this->assertSame('report', RetentionMode::current());
        $this->assertNull(RetentionMode::askedSince());

        $this->artisan('retention:mode', ['mode' => 'ask'])->assertSuccessful();
        $first = RetentionMode::askedSince();
        $this->assertNotNull($first);
        $this->assertSame(now()->toIso8601String(), $first->toIso8601String());

        $this->travel(3)->days();
        $this->artisan('retention:mode', ['mode' => 'ask'])->assertSuccessful();
        $this->assertSame($first->toIso8601String(), RetentionMode::askedSince()?->toIso8601String());

        $this->artisan('retention:mode', ['mode' => 'off'])->assertSuccessful();
        $this->artisan('retention:mode', ['mode' => 'ask'])->assertSuccessful();
        $this->assertSame(now()->toIso8601String(), RetentionMode::askedSince()?->toIso8601String()); // пауза сроков не съедает

        $this->artisan('retention:mode', ['mode' => 'delete'])->assertFailed();
        $this->assertSame('ask', RetentionMode::current());
    }
}
