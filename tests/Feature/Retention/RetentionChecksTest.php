<?php

namespace Tests\Feature\Retention;

use App\Crm\Deals;
use App\Crm\Exceptions\CrmForbidden;
use App\Crm\Journal;
use App\Crm\Pins;
use App\Crm\Viewings;
use App\Enums\ClientTag;
use App\Enums\Direction;
use App\Enums\UnavailableReason;
use App\Models\Client;
use App\Models\Company;
use App\Models\ListingPin;
use App\Models\RetentionCheck;
use App\Models\User;
use App\RealEstate\Listing;
use App\Retention\RetentionChecks;
use App\Retention\RetentionClosed;
use App\Retention\RetentionMode;
use App\Retention\SiteState;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\RealEstateFake;
use Tests\TestCase;

class RetentionChecksTest extends TestCase
{
    use RefreshDatabase;

    private User $lead;

    private User $nino;

    private User $giorgi;

    private ListingPin $pin;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        RealEstateFake::fake();
        $this->travelTo($this->at('2026-12-21 09:00'));
        $this->lead = User::factory()->teamLead(Company::factory()->create(), Direction::Rent)->create();
        $this->nino = User::factory()->agent($this->lead)->create();
        $this->giorgi = User::factory()->agent($this->lead)->create();
        RetentionMode::set(RetentionMode::ASK);
        $this->pin = $this->take($this->nino);
        $this->client = Client::factory()->create(['tags' => [ClientTag::Tenant->value], 'created_by' => $this->nino->id, 'retention_touched_at' => now(), 'retention_touched_by' => $this->nino->id]);
        $this->travelTo($this->at('2027-01-22 10:00'));
        $this->site(SiteState::Removed);
    }

    private function at(string $time): CarbonImmutable
    {
        return CarbonImmutable::parse($time, 'Asia/Tbilisi');
    }

    private function take(User $user): ListingPin
    {
        return app(Pins::class)->take(Listing::fromApi(RealEstateFake::listing(['id' => 41, 'deal_type' => ['id' => 2, 'slug' => 'rent', 'title' => 'rent']]), 'ru'), $user)->refresh();
    }

    private function site(SiteState $state): void
    {
        $this->pin->object()->firstOrFail()->forceFill(['site_state' => $state, 'site_checked_at' => now(), 'site_attempted_at' => now()])->save();
        $this->pin->unsetRelation('object');
    }

    private function checks(): RetentionChecks
    {
        return app(RetentionChecks::class);
    }

    private function ask(ListingPin|Client $record): RetentionCheck
    {
        $check = $this->checks()->open($record);
        $this->assertNotNull($check);

        return $check;
    }

    private function reviewSince(?ListingPin $pin = null): ?string
    {
        return ($pin ?? $this->pin)->refresh()->review_since?->toIso8601String();
    }

    public function test_object_goes_to_review_and_stays_with_its_agent(): void
    {
        $check = $this->ask($this->pin);

        $this->assertSame(now()->toIso8601String(), $this->reviewSince());
        $this->assertSame(ListingPin::ACTIVE, $this->pin->status);
        $this->assertTrue($this->pin->object()->firstOrFail()->isOpen());
        $this->assertSame(SiteState::Removed, $check->site_state);
        $this->assertSame('2027-01-24 23:59', $check->answer_by->setTimezone('Asia/Tbilisi')->format('Y-m-d H:i'));
        $this->assertSame(1, Activity::query()->where('event', Journal::RETENTION_ASKED)->count());
        $this->assertNull($this->checks()->open($this->pin));
        $this->assertSame(1, RetentionCheck::query()->count());
    }

    public function test_client_stays_in_place(): void
    {
        $check = $this->ask($this->client);

        $this->assertFalse($check->needs_tag);
        $this->assertFalse($this->client->refresh()->trashed());
    }

    public function test_protected_object_is_asked_about_but_not_hidden(): void
    {
        app(Pins::class)->saveAgreement($this->pin, ['agreed_price' => '500', 'agreed_currency' => 'USD', 'commission_kind' => 'percent', 'commission_percent' => 50], $this->nino);
        $this->travel(32)->days();
        $this->site(SiteState::Removed);
        $check = $this->ask($this->pin->refresh());

        $this->assertSame(['agreement'], $check->protections);
        $this->assertNull($this->reviewSince());
        $this->travel(3)->days();
        $this->checks()->expireDue();
        $this->assertFalse($this->checks()->isCandidate($check->refresh()));
    }

    public function test_no_question_before_the_term_or_without_a_fresh_site_answer(): void
    {
        $object = $this->pin->object()->firstOrFail();
        $object->forceFill(['site_checked_at' => now()->subHours(25)])->save();
        $this->assertNull($this->checks()->open($this->pin->refresh()));
        $object->forceFill(['site_checked_at' => null, 'site_state' => null])->save();
        $this->assertNull($this->checks()->open($this->pin->refresh()));

        $object->forceFill(['site_checked_at' => now(), 'site_state' => SiteState::Active, 'site_updated_at' => now()->subDay()])->save();
        $this->assertNull($this->checks()->open($this->pin->refresh()));
        $this->assertNull($this->reviewSince());
    }

    public function test_still_returns_the_object_for_another_month(): void
    {
        $check = $this->ask($this->pin);
        $this->checks()->answer($check, 'still', $this->nino);

        $this->assertNull($this->reviewSince());
        $this->assertSame(now()->toIso8601String(), $this->pin->retention_touched_at?->toIso8601String());
        $check->refresh();
        $this->assertSame([RetentionCheck::CLOSED, 'still', $this->nino->id], [$check->status, $check->closed_reason, $check->answered_by]);
        $this->assertSame(1, Activity::query()->where('event', Journal::RETENTION_ANSWERED)->where('causer_id', $this->nino->id)->count());
        $this->assertNull($this->checks()->open($this->pin));

        $this->expectException(RetentionClosed::class);
        $this->checks()->answer($check, 'gone', $this->nino);
    }

    public function test_snooze_three_times_then_the_lead_decides(): void
    {
        $check = $this->ask($this->client);
        foreach ([1, 2, 3] as $n) {
            $this->assertTrue($this->checks()->canSnooze($check, $this->nino));
            $this->checks()->answer($check, 'snooze', $this->nino);
            $check->refresh();
            $this->assertSame($n, $check->snoozes);
            // Отложить в первый день срока ответа не сокращает.
            $this->assertSame(now()->addDays($n === 1 ? 2 : 1)->toDateString(), $check->answer_by->setTimezone('Asia/Tbilisi')->toDateString());
            $this->travel(1)->days();
        }
        $this->assertFalse($this->checks()->canSnooze($check, $this->nino));
        try {
            $this->checks()->answer($check, 'snooze', $this->nino);
            $this->fail('Четвёртое откладывание прошло.');
        } catch (CrmForbidden) {
        }

        $this->travel(1)->days();
        $this->checks()->expireDue();
        $this->assertFalse($this->checks()->isCandidate($check->refresh())); // молча не удаляем: решает тимлид
        $this->checks()->answer($check, 'still', $this->lead);
        $this->assertSame('still', $check->refresh()->closed_reason);
    }

    public function test_gone_is_only_recorded(): void
    {
        $check = $this->ask($this->pin);
        $this->checks()->answer($check, 'gone', $this->nino);

        $this->assertSame(RetentionCheck::GONE, $check->refresh()->status);
        $this->assertTrue($this->checks()->isCandidate($check));
        $this->assertSame(ListingPin::ACTIVE, $this->pin->refresh()->status);
        $this->assertNotNull($this->pin->object()->first());
    }

    public function test_a_stranger_cannot_answer(): void
    {
        $check = $this->ask($this->pin);
        $client = $this->ask($this->client);
        $this->assertTrue($this->checks()->canAnswer($client, $this->lead));
        $this->assertFalse($this->checks()->canAnswer($client, $this->giorgi));

        $this->expectException(CrmForbidden::class);
        $this->checks()->answer($check, 'still', $this->giorgi);
    }

    /** @return array<string, array{Closure(self): mixed}> */
    public static function work(): array
    {
        return [
            'правка реестра' => [fn (self $t) => Journal::record(Journal::PIN_REGISTER_EDITED, $t->pin, [], $t->nino)],
            'сделка' => [fn (self $t) => app(Deals::class)->open($t->pin, Client::factory()->create(), $t->nino)],
            'показ' => [fn (self $t) => app(Viewings::class)->schedule(app(Deals::class)->open($t->pin, Client::factory()->create(), $t->nino), now()->addDay(), null, $t->nino)],
            'передача' => [fn (self $t) => app(Pins::class)->transfer($t->pin, $t->giorgi, $t->lead)],
        ];
    }

    /** @param  Closure(self): mixed  $act */
    #[DataProvider('work')]
    public function test_work_answers_the_question(Closure $act): void
    {
        foreach ([false, true] as $expired) {
            $check = $this->ask($this->pin->refresh());
            if ($expired) {
                $this->travel(3)->days();
                $this->checks()->expireDue();
                $this->assertSame(RetentionCheck::EXPIRED, $check->refresh()->status);
            }
            $act($this);
            $this->assertSame([RetentionCheck::CLOSED, 'activity'], [$check->refresh()->status, $check->closed_reason]);
            $this->assertNull($this->reviewSince());

            // Второй круг — тот же объект ещё через месяц без действий.
            DB::table('deals')->update(['status' => 'lost']);
            DB::table('viewings')->delete();
            $this->pin->update(['user_id' => $this->nino->id]);
            $this->travel(32)->days();
            $this->site(SiteState::Removed);
        }
    }

    public function test_each_agent_answers_for_himself(): void
    {
        $this->travelTo($this->at('2026-12-21 09:30'));
        $second = $this->take($this->giorgi);
        $this->travelTo($this->at('2027-01-22 10:00'));
        $mine = $this->ask($this->pin);
        $other = $this->ask($second);

        $this->checks()->answer($mine, 'still', $this->nino);
        $this->assertSame(RetentionCheck::WAITING, $other->refresh()->status);
        $this->assertNotNull($this->reviewSince($second));
    }

    public function test_released_closed_and_archived_records_drop_their_questions(): void
    {
        $check = $this->ask($this->pin);
        $client = $this->ask($this->client);
        app(Pins::class)->markUnavailable($this->pin, UnavailableReason::OwnerRefused, $this->nino);
        $this->client->delete();
        $this->checks()->closeObsolete();

        $this->assertSame([RetentionCheck::CLOSED, 'obsolete'], [$check->refresh()->status, $check->closed_reason]);
        $this->assertSame([RetentionCheck::CLOSED, 'obsolete'], [$client->refresh()->status, $client->closed_reason]);
    }

    public function test_answer_to_a_question_about_a_released_object_is_refused(): void
    {
        $check = $this->ask($this->pin);
        app(Pins::class)->release($this->pin, $this->nino);

        $this->expectException(RetentionClosed::class);
        $this->checks()->answer($check, 'still', $this->nino);
    }

    /** @return array<string, array{SiteState, bool}> */
    public static function silence(): array
    {
        return ['снято' => [SiteState::Removed, true], 'активно' => [SiteState::Active, false]];
    }

    #[DataProvider('silence')]
    public function test_silence_makes_a_candidate_only_of_a_removed_object(SiteState $state, bool $candidate): void
    {
        $this->site($state);
        $check = $this->ask($this->pin->refresh());
        $this->travelTo($this->at('2027-01-24 23:59'));
        $this->assertSame(0, $this->checks()->expireDue());
        $this->travelTo($this->at('2027-01-25 00:00'));
        $this->assertSame(1, $this->checks()->expireDue());
        $this->assertSame(0, $this->checks()->expireDue());

        $this->assertSame(RetentionCheck::EXPIRED, $check->refresh()->status);
        $this->assertSame($candidate, $this->checks()->isCandidate($check));
    }

    public function test_silent_client_is_a_candidate_unless_untagged_or_newly_protected(): void
    {
        $untagged = Client::factory()->create(['created_by' => $this->nino->id, 'retention_touched_at' => $this->at('2026-12-21 09:00')]);
        $check = $this->ask($this->client);
        $noTag = $this->ask($untagged);
        $this->assertTrue($noTag->needs_tag);
        $this->travel(3)->days();
        $this->checks()->expireDue();

        $this->assertTrue($this->checks()->isCandidate($check->refresh()));
        $this->assertFalse($this->checks()->isCandidate($noTag->refresh()));

        // Эксклюзив появился мимо часов — защита всё равно видна в момент решения.
        $this->client->forceFill(['exclusive_at' => now()])->save();
        $this->assertFalse($this->checks()->isCandidate($check->refresh()));
    }
}
