<?php

namespace Tests\Feature\Crm;

use App\Crm\Deals;
use App\Crm\Pins;
use App\Crm\Viewings;
use App\Enums\Direction;
use App\Enums\ViewingOutcome;
use App\Models\Client;
use App\Models\Company;
use App\Models\Deal;
use App\Models\User;
use App\Models\Viewing;
use App\RealEstate\Listing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Support\RealEstateFake;
use Tests\TestCase;

class ViewingRemindersTest extends TestCase
{
    use RefreshDatabase;

    private User $lead;

    private User $nino;

    private Deal $deal;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lead = User::factory()->teamLead(Company::factory()->create(), Direction::Sale)->create();
        $this->nino = User::factory()->agent($this->lead)->create();
        $listing = Listing::fromApi(RealEstateFake::listing([
            'id' => 41,
            'deal_type' => ['id' => 1, 'slug' => 'sale', 'title' => 'sale'],
        ]), 'ru');
        $pin = app(Pins::class)->take($listing, $this->nino);
        $this->deal = app(Deals::class)->open($pin, Client::factory()->create(), $this->nino);
    }

    private function at(string $time): Carbon
    {
        return Carbon::parse($time, 'Asia/Tbilisi');
    }

    private function viewing(string $time, ?string $setAt = null): Viewing
    {
        $viewing = new Viewing([
            'deal_id' => $this->deal->id,
            'scheduled_at' => $this->at($time),
            'scheduled_set_at' => $this->at($setAt ?? '2026-10-01 10:00'),
        ]);
        $viewing->save();

        return $viewing;
    }

    private function tick(string $now): void
    {
        Carbon::setTestNow($this->at($now));
        $this->artisan('crm:notifications')->assertSuccessful();
    }

    private function sent(User $user, string $kind): int
    {
        return $user->notifications()->get()->filter(
            fn ($n) => str_contains($n->data['title'], match ($kind) {
                'before_24h' => 'За 24 часа',
                'before_2h' => 'Скоро',
                default => 'итог не внесён',
            })
        )->count();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_24h_and_2h_reminders_once_each(): void
    {
        $this->viewing('2026-11-03 14:00');

        $this->tick('2026-11-02 13:50');
        $this->assertSame(0, $this->sent($this->nino, 'before_24h'));

        $this->tick('2026-11-02 14:05');
        $this->tick('2026-11-02 20:00');
        $this->assertSame(1, $this->sent($this->nino, 'before_24h'));
        $this->assertSame(0, $this->sent($this->nino, 'before_2h'));

        $this->tick('2026-11-03 12:05');
        $this->tick('2026-11-03 13:30');
        $this->assertSame(1, $this->sent($this->nino, 'before_24h'));
        $this->assertSame(1, $this->sent($this->nino, 'before_2h'));
        $title = $this->nino->notifications()->get()
            ->first(fn ($n) => str_contains($n->data['title'], 'Скоро'))->data['title'];
        $this->assertStringContainsString('14:00', $title);
        $this->assertStringContainsString('41', $title);
    }

    public function test_no_24h_when_scheduled_closer(): void
    {
        // Показ назначен за 10 часов: «за 24 часа» не существует, остаётся «за 2 часа».
        $this->viewing('2026-11-03 14:00', '2026-11-03 04:00');

        $this->tick('2026-11-03 05:00');
        $this->tick('2026-11-03 12:10');

        $this->assertSame(0, $this->sent($this->nino, 'before_24h'));
        $this->assertSame(1, $this->sent($this->nino, 'before_2h'));
    }

    public function test_no_24h_reminder_after_reschedule_closer(): void
    {
        Carbon::setTestNow($this->at('2026-11-01 10:00'));
        $viewing = app(Viewings::class)->schedule($this->deal, $this->at('2026-11-10 14:00'), null, $this->nino);

        Carbon::setTestNow($this->at('2026-11-03 09:00'));
        app(Viewings::class)->reschedule($viewing, $this->at('2026-11-03 14:00'), $this->nino);

        $this->tick('2026-11-03 09:30');
        $this->assertSame(0, $this->sent($this->nino, 'before_24h'));
        $this->tick('2026-11-03 12:30');
        $this->assertSame(1, $this->sent($this->nino, 'before_2h'));
    }

    public function test_24h_reminder_for_viewing_scheduled_a_week_ahead(): void
    {
        Carbon::setTestNow($this->at('2026-11-01 10:00'));
        app(Viewings::class)->schedule($this->deal, $this->at('2026-11-10 14:00'), null, $this->nino);

        $this->tick('2026-11-09 15:00');
        $this->assertSame(1, $this->sent($this->nino, 'before_24h'));
    }

    public function test_same_day_reschedule_gets_new_2h_reminder(): void
    {
        Carbon::setTestNow($this->at('2026-11-01 10:00'));
        $viewing = app(Viewings::class)->schedule($this->deal, $this->at('2026-11-03 14:00'), null, $this->nino);

        $this->tick('2026-11-03 12:00');
        $this->assertSame(1, $this->sent($this->nino, 'before_2h'));

        Carbon::setTestNow($this->at('2026-11-03 12:30'));
        app(Viewings::class)->reschedule($viewing, $this->at('2026-11-03 17:00'), $this->nino);

        $this->tick('2026-11-03 13:00');
        $this->assertSame(1, $this->sent($this->nino, 'before_2h'), 'новое окно ещё не наступило');
        $this->tick('2026-11-03 15:00');
        $this->assertSame(2, $this->sent($this->nino, 'before_2h'));
    }

    public function test_outcome_request_after_hour_then_daily_from_10(): void
    {
        $viewing = $this->viewing('2026-11-02 10:00');

        $this->tick('2026-11-02 10:55');
        $this->assertSame(0, $this->sent($this->nino, 'outcome'));

        $this->tick('2026-11-02 11:00');
        $this->tick('2026-11-02 11:05');
        $this->assertSame(1, $this->sent($this->nino, 'outcome'));

        $this->tick('2026-11-03 09:00');
        $this->assertSame(1, $this->sent($this->nino, 'outcome'), 'повтор не раньше 10:00');
        $this->tick('2026-11-03 10:00');
        $this->tick('2026-11-03 10:05');
        $this->assertSame(2, $this->sent($this->nino, 'outcome'));

        $viewing->update(['outcome' => ViewingOutcome::AnotherMeeting, 'outcome_at' => now()]);
        $this->tick('2026-11-04 10:00');
        $this->assertSame(2, $this->sent($this->nino, 'outcome'));
    }

    public function test_outcome_request_not_created_at_night_comes_at_08(): void
    {
        $this->viewing('2026-11-02 20:30');

        $this->tick('2026-11-02 21:45');
        $this->assertSame(1, $this->sent($this->nino, 'outcome'));
        DB::table('viewing_reminders')->delete();
        $this->nino->notifications()->delete();

        $this->tick('2026-11-02 22:30');
        $this->tick('2026-11-03 03:00');
        $this->tick('2026-11-03 07:55');
        $this->assertSame(0, $this->sent($this->nino, 'outcome'));

        $this->tick('2026-11-03 08:00');
        $this->tick('2026-11-03 08:05');
        $this->assertSame(1, $this->sent($this->nino, 'outcome'));
    }

    public function test_missed_tick_still_sends_after_10(): void
    {
        $this->viewing('2026-11-02 10:00');
        $this->tick('2026-11-02 11:00');
        $this->assertSame(1, $this->sent($this->nino, 'outcome'));

        // Два дня планировщик молчал.
        $this->tick('2026-11-04 15:00');
        $this->assertSame(2, $this->sent($this->nino, 'outcome'));
    }

    public function test_one_failing_viewing_does_not_stop_the_loop(): void
    {
        $this->viewing('2026-11-02 10:00');
        $other = User::factory()->agent($this->lead)->create();
        $pin2 = app(Pins::class)->take(Listing::fromApi(RealEstateFake::listing([
            'id' => 42,
            'deal_type' => ['id' => 1, 'slug' => 'sale', 'title' => 'sale'],
        ]), 'ru'), $other);
        $deal2 = app(Deals::class)->open($pin2, Client::factory()->create(), $other);
        (new Viewing(['deal_id' => $deal2->id, 'scheduled_at' => $this->at('2026-11-02 10:00'), 'scheduled_set_at' => $this->at('2026-10-01 10:00')]))->save();

        // Ломаем доставку первому агенту: у второго всё равно должно прийти.
        $this->nino->update(['locale' => 'ru']);
        Notification::shouldReceive('send')->once()->andThrow(new \RuntimeException('boom'));
        Notification::shouldReceive('send')->once()->andReturnNull();

        $this->tick('2026-11-02 11:30');
    }

    public function test_no_reminders_for_closed_or_archived(): void
    {
        $viewing = $this->viewing('2026-11-02 14:00');
        $this->tick('2026-11-02 12:30');
        $this->assertSame(1, $this->nino->notifications()->count());

        $viewing->delete();
        $this->tick('2026-11-02 16:00');
        $this->assertSame(1, $this->nino->notifications()->count(), 'архивный показ');

        $viewing->restore();
        $this->deal->delete();
        $this->tick('2026-11-02 16:00');
        $this->assertSame(1, $this->nino->notifications()->count(), 'архивная сделка');

        $this->deal->restore();
        $this->deal->update(['status' => 'won']);
        $this->tick('2026-11-02 16:00');
        $this->assertSame(1, $this->nino->notifications()->count(), 'закрытая сделка');
    }

    public function test_blocked_agent_gets_nothing_and_no_dedupe_row(): void
    {
        $this->viewing('2026-11-02 14:00');
        $this->nino->update(['status' => 'blocked']);

        $this->tick('2026-11-02 12:30');

        $this->assertSame(0, $this->nino->notifications()->count());
        $this->assertDatabaseCount('viewing_reminders', 0);
    }

    public function test_recipient_is_deal_agent_after_transfer(): void
    {
        $this->viewing('2026-11-02 14:00');
        $giorgi = User::factory()->agent($this->lead)->create();
        $this->deal->update(['user_id' => $giorgi->id]);

        $this->tick('2026-11-02 12:30');

        $this->assertSame(0, $this->nino->notifications()->count());
        $this->assertSame(1, $giorgi->notifications()->count());
    }
}
