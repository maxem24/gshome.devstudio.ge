<?php

namespace Tests\Feature\Retention;

use App\Crm\Pins;
use App\Enums\ClientTag;
use App\Enums\Direction;
use App\Enums\Locale;
use App\Enums\UserStatus;
use App\Jobs\CheckRetentionSite;
use App\Models\Client;
use App\Models\Company;
use App\Models\ListingObject;
use App\Models\ListingPin;
use App\Models\RetentionCheck;
use App\Models\User;
use App\Notifications\RetentionQuestion;
use App\RealEstate\Listing;
use App\Retention\RetentionChecks;
use App\Retention\RetentionMode;
use App\Retention\SiteState;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\RealEstateFake;
use Tests\TestCase;

class RetentionRunTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $lead;

    private User $nino;

    protected function setUp(): void
    {
        parent::setUp();
        RealEstateFake::fake();
        Notification::fake();
        Queue::fake();
        $this->at('2026-12-21 21:30');
        $this->company = Company::factory()->create();
        $this->lead = User::factory()->teamLead($this->company, Direction::Rent)->create();
        $this->nino = User::factory()->agent($this->lead)->create();
    }

    private function at(string $time): void
    {
        $this->travelTo(CarbonImmutable::parse($time, 'Asia/Tbilisi'));
    }

    private function pin(int $id = 41, ?User $user = null): ListingPin
    {
        return app(Pins::class)->take(Listing::fromApi(RealEstateFake::listing(['id' => $id, 'cluster' => null, 'title' => ['ru' => 'Квартира '.$id], 'deal_type' => ['id' => 2, 'slug' => 'rent', 'title' => 'rent']]), 'ru'), $user ?? $this->nino)->refresh();
    }

    private function site(ListingPin $pin, SiteState $state, ?string $updated = null): void
    {
        $pin->object()->firstOrFail()->forceFill(array_filter(['site_state' => $state, 'site_checked_at' => now(), 'site_attempted_at' => now(), 'site_updated_at' => $updated]))->save();
    }

    private function run2(): void
    {
        $this->artisan('retention:run')->assertSuccessful();
        $this->artisan('retention:run')->assertSuccessful();
    }

    private function sent(User $user, string $kind): int
    {
        return Notification::sent($user, RetentionQuestion::class, fn (RetentionQuestion $n) => $n->kind === $kind)->count();
    }

    public function test_the_whole_way_from_taking_an_object_to_silence(): void
    {
        $pin = $this->pin();
        RetentionMode::set(RetentionMode::ASK);

        $this->at('2027-01-20 21:00');
        $this->run2();
        Queue::assertNothingPushed();
        $this->at('2027-01-20 21:40');
        $this->run2();
        Queue::assertPushed(CheckRetentionSite::class, 1);
        $this->site($pin, SiteState::Removed);

        $this->at('2027-01-21 19:50');
        $this->run2();
        $this->assertSame(0, RetentionCheck::query()->count());
        $this->at('2027-01-21 21:40');
        $this->site($pin, SiteState::Removed);
        $this->run2();
        $this->assertSame(0, RetentionCheck::query()->count()); // вечером не спрашиваем

        $this->at('2027-01-22 10:00');
        $this->run2();
        foreach ([$this->nino, $this->lead] as $user) {
            $this->assertSame([1, 0], [$this->sent($user, 'ask'), $this->sent($user, 'remind')]);
        }
        foreach (['2027-01-22 12:10' => 0, '2027-01-23 11:50' => 0, '2027-01-23 12:00' => 1, '2027-01-24 12:10' => 2, '2027-01-24 23:50' => 2, '2027-01-25 00:00' => 2, '2027-01-25 12:00' => 2] as $time => $reminders) {
            $this->at($time);
            $this->run2();
            $this->assertSame([1, $reminders], [$this->sent($this->nino, 'ask'), $this->sent($this->nino, 'remind')], $time);
            $this->assertSame($reminders, $this->sent($this->lead, 'remind'), $time);
        }

        $check = RetentionCheck::query()->sole();
        $this->assertSame(RetentionCheck::EXPIRED, $check->status);
        $this->assertTrue(app(RetentionChecks::class)->isCandidate($check));
        $this->assertSame([1, 1], [ListingPin::query()->count(), ListingObject::query()->count()]);
    }

    public function test_site_update_a_day_before_the_term_cancels_the_question(): void
    {
        $pin = $this->pin();
        RetentionMode::set(RetentionMode::ASK);
        $this->at('2027-01-22 10:00');
        $this->site($pin, SiteState::Active, '2027-01-20T12:00:00+04:00');
        $this->run2();

        $this->assertSame(0, RetentionCheck::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_silent_site_is_asked_again_in_six_hours_and_nothing_changes(): void
    {
        $pin = $this->pin();
        RetentionMode::set(RetentionMode::ASK);
        foreach (['2027-01-22 10:00' => 1, '2027-01-22 15:50' => 1, '2027-01-22 16:10' => 2] as $time => $pushed) {
            $this->at($time);
            $this->run2();
            Queue::assertPushed(CheckRetentionSite::class, $pushed);
        }
        $this->assertNull($pin->refresh()->review_since);
        Notification::assertNothingSent();
    }

    public function test_sites_are_checked_a_few_at_a_time(): void
    {
        foreach (range(1, 10) as $id) {
            $this->pin($id);
        }
        RetentionMode::set(RetentionMode::ASK);
        $this->at('2027-01-22 10:00');
        $this->artisan('retention:run');
        Queue::assertPushed(CheckRetentionSite::class, 3);
        $this->artisan('retention:run');
        Queue::assertPushed(CheckRetentionSite::class, 6);
    }

    public function test_answer_and_snooze_stop_reminders(): void
    {
        $client = $this->client();
        RetentionMode::set(RetentionMode::ASK);
        $this->at('2027-01-22 10:00');
        $this->run2();
        $check = RetentionCheck::query()->sole();

        $this->at('2027-01-23 11:00');
        app(RetentionChecks::class)->answer($check, 'snooze', $this->nino);
        $this->at('2027-01-23 12:10');
        $this->run2();
        $this->assertSame(0, $this->sent($this->nino, 'remind'));
        $this->at('2027-01-24 12:00');
        $this->run2();
        $this->assertSame(1, $this->sent($this->nino, 'remind'));

        app(RetentionChecks::class)->answer($check, 'still', $this->nino);
        $this->at('2027-01-25 12:00');
        $this->run2();
        $this->assertSame(1, $this->sent($this->nino, 'remind'));
        $this->assertNotNull($client->fresh());
    }

    /** @param  list<ClientTag>  $tags */
    private function client(array $tags = [ClientTag::Tenant]): Client
    {
        return Client::factory()->create([
            'first_name' => 'Секретное', 'phone_e164' => '+995555000111', 'tags' => array_map(fn (ClientTag $t) => $t->value, $tags),
            'created_by' => $this->lead->id, 'retention_touched_at' => now(), 'retention_touched_by' => $this->nino->id,
        ]);
    }

    /** @return array<string, array{string}> */
    public static function quietModes(): array
    {
        return ['off' => ['off'], 'report' => ['report']];
    }

    #[DataProvider('quietModes')]
    public function test_quiet_modes_ask_nobody(string $mode): void
    {
        $pin = $this->pin();
        $this->client();
        RetentionMode::set($mode);
        $this->at('2027-03-01 12:00');
        $this->site($pin, SiteState::Removed);
        $this->run2();

        Notification::assertNothingSent();
        Queue::assertNothingPushed();
        $this->assertSame(0, RetentionCheck::query()->count());
        $this->assertNull($pin->refresh()->review_since);
    }

    public function test_report_mode_reads_dates_from_cards_once_a_day(): void
    {
        $pin = $this->pin();
        RetentionMode::set(RetentionMode::REPORT);
        Http::swap(new Factory); // первый ответ из setUp иначе заслонит карточку
        RealEstateFake::fake(cards: [41 => ['sort_at' => '2026-12-25T10:00:00+04:00'] + RealEstateFake::listing(['id' => 41])]);
        $this->at('2026-12-26 09:00');
        $this->run2();

        $this->assertSame('2026-12-25', $pin->object()->firstOrFail()->site_updated_at?->toDateString());
        $this->assertTrue(Cache::has('retention:site-dates:2026-12-26'));
    }

    public function test_old_records_count_from_the_day_of_switching_on(): void
    {
        $client = $this->client();
        $client->forceFill(['retention_touched_at' => null])->save();
        DB::table('clients')->update(['updated_at' => '2025-01-01T00:00:00+04:00']);
        $this->at('2027-01-10 12:00');
        RetentionMode::set(RetentionMode::ASK);
        $this->run2();
        $this->at('2027-01-24 11:50');
        $this->run2();
        $this->assertSame(0, RetentionCheck::query()->count());
        $this->at('2027-01-24 12:10');
        $this->run2();
        $this->assertSame(1, RetentionCheck::query()->count());
    }

    public function test_who_is_asked(): void
    {
        $owner = User::factory()->companyOwner($this->company)->create();
        $this->client();
        RetentionMode::set(RetentionMode::ASK);
        $this->nino->forceFill(['status' => UserStatus::Blocked])->save();
        $this->at('2027-01-22 10:00');
        $this->run2();
        $this->assertSame([0, 1, 0], [$this->sent($this->nino, 'ask'), $this->sent($this->lead, 'ask'), $this->sent($owner, 'ask')]);

        $this->lead->forceFill(['status' => UserStatus::Blocked])->save();
        $this->at('2027-01-23 12:00');
        $this->run2();
        $this->assertSame([0, 1], [$this->sent($this->lead, 'remind'), $this->sent($owner, 'remind')]);
    }

    public function test_texts_have_no_personal_data_in_any_language(): void
    {
        $pin = $this->pin();
        $tenant = $this->client();
        $make = fn (array $a) => (new RetentionCheck)->forceFill($a + ['id' => 5, 'status' => 'waiting', 'needs_tag' => false, 'protections' => [], 'asked_at' => now(), 'answer_by' => now()]);
        $removed = new RetentionQuestion($make(['subject_type' => 'pin', 'subject_id' => $pin->id, 'site_state' => SiteState::Removed]));
        $live = new RetentionQuestion($make(['subject_type' => 'pin', 'subject_id' => $pin->id, 'site_state' => SiteState::Active, 'protections' => ['publication']]), 'remind');
        $client = new RetentionQuestion($make(['subject_type' => 'client', 'subject_id' => $tenant->id]));
        $untagged = new RetentionQuestion($make(['subject_type' => 'client', 'subject_id' => $tenant->id, 'needs_tag' => true]));

        $this->assertStringContainsString('снято на ss.ge и не обновлялось', $removed->text('ru'));
        $this->assertStringContainsString('Напоминание. ', $live->text('ru'));
        $this->assertStringContainsString('ещё опубликовано', $live->text('ru'));
        $this->assertStringContainsString('поставьте метку', $untagged->text('ru'));
        $this->assertArrayNotHasKey('still', RetentionQuestion::answersFor($untagged->check));
        foreach (Locale::cases() as $locale) {
            foreach ([$removed, $live, $client, $untagged] as $question) {
                $text = $question->text($locale->value);
                $this->assertStringNotContainsString('retention.', $text);
                $this->assertStringNotContainsString('Секретное', $text);
                $this->assertStringNotContainsString('555000111', $text);
            }
        }
    }

    public function test_update_on_the_site_after_the_question_brings_the_object_back(): void
    {
        $pin = $this->pin();
        RetentionMode::set(RetentionMode::ASK);
        $this->at('2027-01-22 10:00');
        $this->site($pin, SiteState::Active);
        $this->run2();
        $this->assertNotNull($pin->refresh()->review_since);

        $this->at('2027-01-23 10:00');
        $pin->object()->firstOrFail()->forceFill(['site_updated_at' => now()->subHour()])->save();
        $this->run2();

        $this->assertNull($pin->refresh()->review_since);
        $this->assertSame('site_updated', RetentionCheck::query()->sole()->closed_reason);
    }

    public function test_site_update_does_not_cancel_the_answer_sold(): void
    {
        $pin = $this->pin();
        RetentionMode::set(RetentionMode::ASK);
        $this->at('2027-01-22 10:00');
        $this->site($pin, SiteState::Active);
        $this->run2();
        app(RetentionChecks::class)->answer(RetentionCheck::query()->sole(), 'gone', $this->nino);
        $pin->object()->firstOrFail()->forceFill(['site_updated_at' => now()])->save();
        $this->run2();

        $this->assertSame(RetentionCheck::GONE, RetentionCheck::query()->sole()->status);
    }

    public function test_switching_off_returns_objects_and_switching_on_starts_afresh(): void
    {
        $pin = $this->pin();
        RetentionMode::set(RetentionMode::ASK);
        $this->at('2027-01-22 10:00');
        $this->site($pin, SiteState::Removed);
        $this->run2();
        $this->assertNotNull($pin->refresh()->review_since);

        RetentionMode::set(RetentionMode::OFF);
        $this->assertNull($pin->refresh()->review_since);
        $this->assertSame('paused', RetentionCheck::query()->sole()->closed_reason);

        $this->at('2027-03-22 12:00');
        RetentionMode::set(RetentionMode::ASK);
        $this->site($pin, SiteState::Removed);
        $this->run2();
        $this->assertSame(0, RetentionCheck::query()->open()->count());
        $this->assertSame('2027-03-22', RetentionMode::askedSince()?->toDateString());
        $this->at('2027-03-25 12:00');
        RetentionMode::set(RetentionMode::ASK); // повтор команды день включения не сдвигает
        $this->assertSame('2027-03-22', RetentionMode::askedSince()?->toDateString());
    }

    public function test_no_question_is_opened_while_questions_are_off(): void
    {
        $client = $this->client();
        $this->at('2027-03-01 12:00');
        RetentionMode::set(RetentionMode::REPORT);

        $this->assertNull(app(RetentionChecks::class)->open($client));
    }

    public function test_old_base_is_asked_a_few_a_day_and_the_lead_is_not_flooded(): void
    {
        $giorgi = User::factory()->agent($this->lead)->create();
        foreach ([$this->nino, $giorgi] as $agent) {
            foreach (range(1, 12) as $n) {
                Client::factory()->create(['tags' => ['tenant'], 'created_by' => $agent->id, 'retention_touched_at' => now(), 'retention_touched_by' => $agent->id]);
            }
        }
        RetentionMode::set(RetentionMode::ASK);
        $this->at('2027-01-22 10:00');
        $this->run2();
        $this->assertSame(10, RetentionCheck::query()->count()); // по 5 на агента
        $this->assertSame([5, 0], [$this->sent($this->nino, 'ask'), $this->sent($this->nino, 'more')]);
        $this->assertSame([5, 1], [$this->sent($this->lead, 'ask'), $this->sent($this->lead, 'more')]);

        $this->at('2027-01-23 12:00');
        $this->run2();
        $this->assertSame(20, RetentionCheck::query()->count());
        $this->assertSame(5, $this->sent($this->lead, 'remind'));
        $this->at('2027-01-24 12:00');
        $this->run2();
        $this->assertSame(24, RetentionCheck::query()->count());
    }

    public function test_silent_site_does_not_starve_other_objects(): void
    {
        foreach (range(1, 9) as $id) {
            $this->pin($id);
        }
        config(['retention.site_retry_hours' => 0]);
        RetentionMode::set(RetentionMode::ASK);
        foreach (['10:00', '10:10', '10:20'] as $time) {
            $this->at('2027-01-22 '.$time);
            $this->artisan('retention:run');
        }

        $this->assertSame(0, ListingObject::query()->whereNull('site_attempted_at')->count());
    }

    public function test_answer_of_the_lead_leaves_the_client_with_the_agent(): void
    {
        $client = $this->client();
        RetentionMode::set(RetentionMode::ASK);
        $this->at('2027-01-22 10:00');
        $this->run2();
        app(RetentionChecks::class)->answer(RetentionCheck::query()->sole(), 'still', $this->lead);
        $this->assertSame($this->nino->id, $client->refresh()->retention_touched_by);
        $this->assertSame('2027-01-22', $client->retention_touched_at?->toDateString());

        $this->at('2027-02-06 10:00');
        $this->run2();
        $this->assertSame(2, $this->sent($this->nino, 'ask'));
    }

    public function test_question_is_not_opened_when_there_is_nobody_to_ask(): void
    {
        $this->client();
        RetentionMode::set(RetentionMode::ASK);
        foreach ([$this->nino, $this->lead] as $user) {
            $user->forceFill(['status' => UserStatus::Blocked])->save();
        }
        $this->at('2027-01-22 10:00');
        $this->run2();

        $this->assertSame(0, RetentionCheck::query()->count());
    }

    public function test_one_broken_card_does_not_repeat_the_sweep_every_ten_minutes(): void
    {
        $this->pin();
        RetentionMode::set(RetentionMode::REPORT);
        Http::swap(new Factory);
        Http::fake(['*' => Http::response('', 429)]);
        $sent = [];
        foreach (['09:00', '09:10', '09:50', '10:10'] as $time) {
            $this->at('2026-12-26 '.$time);
            $this->artisan('retention:run');
            $sent[] = Http::recorded()->count();
        }

        $this->assertSame([$sent[0], $sent[0], $sent[0]], array_slice($sent, 0, 3));
        $this->assertGreaterThan($sent[0], $sent[3]);
    }

    public function test_silence_about_an_active_object_is_reminded_every_day_until_someone_reacts(): void
    {
        $pin = $this->pin();
        RetentionMode::set(RetentionMode::ASK);
        $this->at('2027-01-22 10:00');
        $this->site($pin, SiteState::Active);
        $this->run2();
        foreach (['2027-01-23' => 1, '2027-01-24' => 2, '2027-01-25' => 3, '2027-01-26' => 4, '2027-02-10' => 5] as $day => $reminders) {
            $this->at($day.' 12:00');
            $this->site($pin, SiteState::Active);
            $this->run2();
            $this->assertSame([$reminders, $reminders], [$this->sent($this->nino, 'remind'), $this->sent($this->lead, 'remind')], $day);
        }
        $check = RetentionCheck::query()->sole();
        $this->assertSame(RetentionCheck::EXPIRED, $check->status);
        $this->assertStringNotContainsString('Ответьте до', (new RetentionQuestion($check, 'remind'))->text('ru'));

        app(RetentionChecks::class)->answer($check, 'still', $this->lead);
        $this->at('2027-02-11 12:00');
        $this->run2();
        $this->assertSame(5, $this->sent($this->nino, 'remind'));
    }

    public function test_no_reminders_after_silence_when_the_listing_is_gone_or_the_site_is_silent(): void
    {
        $pin = $this->pin();
        RetentionMode::set(RetentionMode::ASK);
        $this->at('2027-01-22 10:00');
        $this->site($pin, SiteState::Active);
        $this->run2();
        $this->at('2027-01-25 12:00'); // ответ сайта трёхдневной давности — активен ли, не знаем: сначала проверяем
        Queue::fake();
        $this->run2();
        $this->assertSame(0, $this->sent($this->nino, 'remind'));
        Queue::assertPushed(CheckRetentionSite::class, 1);

        $this->site($pin, SiteState::Removed);
        $this->run2();
        $this->at('2027-01-27 12:00');
        Queue::fake();
        $this->run2();
        $this->assertSame(0, $this->sent($this->nino, 'remind'));
        Queue::assertNothingPushed();
        $this->assertTrue(app(RetentionChecks::class)->isCandidate(RetentionCheck::query()->sole()));
    }
}
