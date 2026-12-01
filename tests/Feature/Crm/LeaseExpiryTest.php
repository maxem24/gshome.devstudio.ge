<?php

namespace Tests\Feature\Crm;

use App\Crm\Deals;
use App\Crm\Lease;
use App\Crm\Pins;
use App\Enums\Direction;
use App\Models\Client;
use App\Models\Company;
use App\Models\Deal;
use App\Models\Task;
use App\Models\TelegramMessage;
use App\Models\User;
use App\Notifications\LeaseExpiring;
use App\RealEstate\Listing;
use App\Telegram\Messages\CompanyMessage;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\RealEstateFake;
use Tests\TestCase;

class LeaseExpiryTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $lead;

    private User $nino;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        config(['telegram.token' => 'test-token']);
        RealEstateFake::configure();
        RealEstateFake::fake(cards: [61 => RealEstateFake::listing([
            'id' => 61, 'contact' => ['phone_e164' => '+995500500500'],
        ])]);
        Queue::fake();

        $this->company = Company::factory()->create();
        $this->company->forceFill(['telegram_chat_id' => -500, 'telegram_locale' => 'ru'])->save();
        $this->lead = User::factory()->teamLead($this->company, Direction::Rent)->create(['name' => 'Giorgi Lead']);
        $this->nino = User::factory()->agent($this->lead)->create(['name' => 'Nino Beridze']);
        $this->owner = User::factory()->companyOwner($this->company)->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Выигранная аренда, конец договора `$end`. */
    private function won(string $end, ?User $agent = null, int $id = 61): Deal
    {
        $agent ??= $this->nino;
        $listing = Listing::fromApi(RealEstateFake::listing([
            'id' => $id, 'deal_type' => ['id' => 2, 'slug' => 'rent', 'title' => 'rent'],
        ]), 'ru');
        $pin = app(Pins::class)->take($listing, $agent);
        $deal = app(Deals::class)->open($pin, Client::factory()->create($id === 61 ? ['phone_e164' => '+995501501501'] : []), $agent);
        app(Deals::class)->win($deal, '300', 'USD', $agent, null, new Lease(CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse($end)));

        return $deal->fresh();
    }

    private function tick(string $now): void
    {
        Carbon::setTestNow(Carbon::parse($now, 'Asia/Tbilisi'));
        $this->artisan('crm:notifications')->assertSuccessful();
    }

    private function got(User $user): int
    {
        return $user->notifications()->get()->filter(fn ($n) => str_contains($n->data['title'], 'заканчивается аренда'))->count();
    }

    private function systemTasks(): int
    {
        return Task::query()->where('body', 'like', 'Связаться с арендатором%')->count();
    }

    public function test_notice_once_30_days_before(): void
    {
        $deal = $this->won('2027-01-05');

        $this->tick('2026-12-05 09:55');
        $this->assertSame(0, $this->got($this->nino), 'before 10:00 nothing is sent');

        $this->tick('2026-12-06 10:00');
        $this->assertSame(1, $this->got($this->nino));
        $this->assertSame(1, $this->systemTasks());
        $this->assertSame('2027-01-05', $deal->fresh()->lease_notice_for->toDateString());
        $this->assertSame(1, Activity::query()->where('event', 'lease.expiring')->count());

        $this->tick('2026-12-06 10:05');
        $this->tick('2026-12-07 10:00');
        $this->assertSame(1, $this->got($this->nino));
        $this->assertSame(1, $this->systemTasks());
    }

    public function test_too_early_and_expired_leases_are_skipped(): void
    {
        $this->won('2027-02-01');
        $this->tick('2026-12-01 10:00');
        $this->assertSame(0, $this->got($this->nino));

        $this->tick('2027-02-02 10:00');
        $this->assertSame(0, $this->got($this->nino));
    }

    public function test_changed_end_date_notifies_again_once(): void
    {
        $deal = $this->won('2027-01-05');
        $this->tick('2026-12-10 10:00');
        $this->assertSame(1, $this->got($this->nino));

        app(Deals::class)->updateLease($deal, new Lease(CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2027-01-10')), $this->nino);
        $this->tick('2026-12-11 10:00');
        $this->tick('2026-12-12 10:00');

        $this->assertSame(2, $this->got($this->nino));
        $this->assertSame('2027-01-10', $deal->fresh()->lease_notice_for->toDateString());
    }

    public function test_recipients_leads_or_company_owner(): void
    {
        $partnerCompany = Company::factory()->create();
        $partnerLead = User::factory()->teamLead($partnerCompany, Direction::Rent)->create();
        $partner = User::factory()->agent($partnerLead)->create();
        $partnerOwner = User::factory()->companyOwner($partnerCompany)->create();
        // У тимлида своего тимлида нет — получают владельцы компании.
        $deal = $this->won('2027-01-05');
        $deal->forceFill(['partner_user_id' => $partner->id])->save();

        $ids = app(Deals::class)->leaseRecipients($deal->fresh())->pluck('id')->sort()->values()->all();
        $this->assertSame(collect([$this->nino->id, $this->lead->id, $partner->id, $partnerLead->id])->sort()->values()->all(), $ids);

        // Тимлид неактивен — вместо него владельцы компании.
        $this->lead->forceFill(['status' => 'blocked'])->save();
        $ids = app(Deals::class)->leaseRecipients($deal->fresh())->pluck('id')->all();
        $this->assertContains($this->owner->id, $ids);
        $this->assertNotContains($this->lead->id, $ids);

        // Сам тимлид как агент без вышестоящего: получает сам и владельцы.
        $this->lead->forceFill(['status' => 'active'])->save();
        $deal2 = $this->won('2027-01-05', $this->lead, 62);
        $ids2 = app(Deals::class)->leaseRecipients($deal2)->pluck('id')->sort()->values()->all();
        $this->assertSame(collect([$this->lead->id, $this->owner->id])->sort()->values()->all(), $ids2);
        $this->assertNotContains($partnerOwner->id, $ids2);
    }

    public function test_inactive_agent_task_goes_to_lead_then_owner(): void
    {
        $this->won('2027-01-05');
        $this->nino->forceFill(['status' => 'archived'])->save();

        $this->tick('2026-12-10 10:00');
        $this->assertSame(0, $this->got($this->nino));
        $this->assertSame(1, $this->got($this->lead));
        $this->assertSame($this->lead->id, Task::query()->firstOrFail()->assignee_id);

        $this->lead->forceFill(['status' => 'blocked'])->save();
        $this->won('2027-01-06', $this->nino, 62);
        $this->tick('2026-12-11 10:00');
        $this->assertSame($this->owner->id, Task::query()->latest('id')->firstOrFail()->assignee_id);
        $this->assertSame(1, $this->got($this->owner));
    }

    public function test_task_author_is_assignee_with_source_lease(): void
    {
        $this->won('2027-01-05');
        $this->tick('2026-12-10 10:00');

        $task = Task::query()->firstOrFail();
        $this->assertSame($this->nino->id, $task->assignee_id);
        $this->assertSame($this->nino->id, $task->author_id);
        $this->assertSame('2027-01-05', $task->due_at->copy()->timezone('Asia/Tbilisi')->toDateString());
        $created = Activity::query()->where('event', 'task.created')->firstOrFail();
        $this->assertSame('lease', $created->getExtraProperty('source'));
        // Система не шлёт «вам поставили задачу»: хватает уведомления о конце аренды.
        $this->assertSame(0, $this->nino->notifications()->get()->filter(fn ($n) => str_contains($n->data['title'], 'поставил задачу'))->count());
        $this->assertSame(1, $this->got($this->nino));
    }

    public function test_lease_expiring_posted_to_company_chat(): void
    {
        $this->won('2027-01-05');
        TelegramMessage::query()->delete();
        $this->tick('2026-12-10 10:00');

        $row = TelegramMessage::query()->where('kind', 'company')
            ->whereIn('activity_id', DB::table('activity_log')->where('event', 'lease.expiring')->pluck('id'))->firstOrFail();
        $activity = Activity::query()->findOrFail($row->activity_id);
        $this->assertNull($activity->causer_id);

        $html = CompanyMessage::render($row)->html;
        $this->assertStringContainsString('Через 26 дн. (05.01)', $html);
        $this->assertStringContainsString('#61', $html);
        $this->assertStringContainsString('მეპ: 500500500', $html);
        $this->assertStringContainsString('კლი: 501501501', $html);
        $this->assertStringContainsString('/deals/', $html);
    }

    public function test_runs_after_missed_10am_tick(): void
    {
        $this->won('2027-01-05');
        $this->tick('2026-12-10 16:40');

        $this->assertSame(1, $this->got($this->nino));
    }

    public function test_company_message_for_old_end_date_is_dropped(): void
    {
        $deal = $this->won('2027-01-05');
        TelegramMessage::query()->delete();
        $this->tick('2026-12-10 10:00');
        $row = TelegramMessage::query()->where('kind', 'company')
            ->whereIn('activity_id', DB::table('activity_log')->where('event', 'lease.expiring')->pluck('id'))->firstOrFail();
        $this->assertNotNull(CompanyMessage::render($row));

        app(Deals::class)->updateLease($deal, new Lease(CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2027-02-10')), $this->nino);

        $this->assertNull(CompanyMessage::render($row->fresh()));
    }

    public function test_personal_notice_for_old_end_date_is_dropped(): void
    {
        $deal = $this->won('2027-01-05');
        $notification = new LeaseExpiring($deal);
        $payload = $notification->telegramPayload();
        $this->assertSame('2027-01-05', $payload['lease_ends_on']);
        $this->assertNotNull(LeaseExpiring::fromTelegramPayload($payload));

        app(Deals::class)->updateLease($deal, new Lease(CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2027-02-10')), $this->nino);

        $this->assertNull(LeaseExpiring::fromTelegramPayload($payload));
        $this->assertNull($notification->toTelegram($this->nino));
    }

    public function test_one_failing_recipient_does_not_roll_back_the_notice(): void
    {
        Exceptions::fake();
        $deal = $this->won('2027-01-05');
        Event::listen(NotificationSending::class, function (NotificationSending $event): void {
            if ($event->notifiable instanceof User && $event->notifiable->is($this->nino)) {
                throw new RuntimeException('boom');
            }
        });

        $this->tick('2026-12-10 10:00');

        $this->assertSame('2027-01-05', $deal->fresh()->lease_notice_for->toDateString());
        $this->assertSame(1, $this->systemTasks());
        $this->assertSame(0, $this->got($this->nino));
        $this->assertSame(1, $this->got($this->lead));
        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'boom');
    }
}
