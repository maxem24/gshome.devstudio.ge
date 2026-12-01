<?php

namespace Tests\Feature\Telegram;

use App\Crm\CrmDemo;
use App\Crm\Deals;
use App\Crm\Pins;
use App\Crm\Tasks;
use App\Crm\Viewings;
use App\Enums\DealStatus;
use App\Enums\Direction;
use App\Enums\ViewingOutcome;
use App\Models\Client;
use App\Models\Company;
use App\Models\Deal;
use App\Models\ListingObject;
use App\Models\TelegramMessage;
use App\Models\User;
use App\Models\Viewing;
use App\Notifications\ObjectClosed;
use App\Notifications\TaskAssigned;
use App\Notifications\ViewingOutcomeRequest;
use App\Notifications\ViewingReminder;
use App\Notifications\ViewingScheduled;
use App\RealEstate\Listing;
use App\Telegram\Contracts\ToTelegram;
use Database\Seeders\OrgDemoSeeder;
use Illuminate\Contracts\Notifications\Dispatcher as NotificationDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\Support\RealEstateFake;
use Tests\TestCase;

class PersonalNotificationsTest extends TestCase
{
    use RefreshDatabase;

    private User $lead;

    private User $nino;

    private User $partner;

    private Client $client;

    private Deal $deal;

    protected function setUp(): void
    {
        parent::setUp();
        config(['telegram.token' => 'test-token']);
        Queue::fake();
    }

    /** Сделка с агентом и партнёром; демо-тесту она мешает (ему нужны только люди OrgDemoSeeder). */
    private function fixtures(): void
    {
        $this->lead = User::factory()->teamLead(Company::factory()->create(), Direction::Sale)->create();
        $this->nino = User::factory()->agent($this->lead)->create();
        $this->partner = User::factory()->agent($this->lead)->create();
        $this->client = Client::factory()->create(['first_name' => 'Zurabishvili', 'phone_e164' => '+995599123456']);
        $listing = Listing::fromApi(RealEstateFake::listing([
            'id' => 41,
            'deal_type' => ['id' => 1, 'slug' => 'sale', 'title' => 'sale'],
        ]), 'ru');
        $pin = app(Pins::class)->take($listing, $this->nino);
        $this->deal = app(Deals::class)->open($pin, $this->client, $this->nino);
        app(Deals::class)->setPartner($this->deal, $this->partner, $this->nino);
        $this->deal = $this->deal->fresh();
    }

    private function link(User $user, int $chat): void
    {
        $user->forceFill(['telegram_chat_id' => $chat])->save();
    }

    /** @return list<int> user ids, получившие сообщение в очередь */
    private function recipients(): array
    {
        return TelegramMessage::query()->where('notification_type', ViewingScheduled::class)->pluck('user_id')->sort()->values()->all();
    }

    private function rendered(TelegramMessage $row): string
    {
        $message = $row->notification_type::fromTelegramPayload($row->notification_payload)?->toTelegram($row->user);
        $this->assertNotNull($message);

        return $message->html;
    }

    public function test_scheduled_notifies_agent_and_partner_not_author(): void
    {
        $this->fixtures();
        $this->link($this->nino, 1001);
        $this->link($this->partner, 1002);
        $this->link($this->lead, 1003);

        // Назначает руководитель: получают агент и партнёр, он сам — нет.
        app(Viewings::class)->schedule($this->deal, now()->addDay(), null, $this->lead);
        $this->assertSame([$this->nino->id, $this->partner->id], $this->recipients());

        // Назначает агент: остаётся только партнёр.
        TelegramMessage::query()->delete();
        $viewing = app(Viewings::class)->schedule($this->deal, now()->addDays(2), null, $this->nino);
        $this->assertSame([$this->partner->id], $this->recipients());

        TelegramMessage::query()->delete();
        app(Viewings::class)->reschedule($viewing, now()->addDays(3), $this->lead);
        $this->assertSame([$this->nino->id, $this->partner->id], $this->recipients());
        $row = TelegramMessage::query()->where('user_id', $this->nino->id)->firstOrFail();
        $this->assertNotNull($row->notification_payload['from']);
        $this->assertStringContainsString('#41', $this->rendered($row));
    }

    public function test_personal_message_has_no_client_phone_or_name(): void
    {
        $this->fixtures();
        $this->link($this->nino, 1001);
        $viewing = app(Viewings::class)->schedule($this->deal, now()->addDay(), 'ring the bell', $this->lead);

        $row = TelegramMessage::query()->firstOrFail();
        $html = $this->rendered($row);
        $this->assertStringNotContainsString('599123456', $html);
        $this->assertStringNotContainsString('Zurabishvili', $html);
        $this->assertStringNotContainsString('ring the bell', $html);
        $this->assertStringContainsString('#41', $html);
        $this->assertStringContainsString('href="', $html);
        $this->assertStringNotContainsString('599123456', json_encode($row->notification_payload));

        $outcome = (new ViewingOutcomeRequest($viewing))->toTelegram($this->nino);
        $this->assertNotNull($outcome);
        $this->assertStringNotContainsString('599123456', $outcome->html.json_encode($outcome->inlineKeyboard));
        $this->assertStringNotContainsString('Zurabishvili', $outcome->html);
    }

    public function test_unlinked_user_gets_only_bell(): void
    {
        $this->fixtures();
        app(Viewings::class)->schedule($this->deal, now()->addDay(), null, $this->lead);

        $this->assertSame(0, TelegramMessage::query()->count());
        $this->assertSame(1, $this->nino->notifications()->count());
        $this->assertSame(1, $this->partner->notifications()->count());
        $this->assertSame(0, $this->lead->notifications()->count());
    }

    public function test_linked_user_gets_bell_and_telegram(): void
    {
        $this->fixtures();
        $this->link($this->nino, 1001);
        $viewing = app(Viewings::class)->schedule($this->deal, now()->addDay(), null, $this->lead);

        $this->assertSame(1, $this->nino->notifications()->count());
        $this->assertSame(1, TelegramMessage::query()->where('user_id', $this->nino->id)->count());

        // Кнопки итога: по одной в ряд, callback_data — vo:{id}:{outcome}.
        $message = (new ViewingOutcomeRequest($viewing))->toTelegram($this->nino);
        $this->assertNotNull($message);
        $this->assertCount(count(ViewingOutcome::cases()), $message->inlineKeyboard);
        $this->assertSame('vo:'.$viewing->id.':success', $message->inlineKeyboard[0][0]['callback_data']);
        $this->assertCount(1, $message->inlineKeyboard[0]);
    }

    public function test_outcome_request_skipped_if_outcome_set_before_delivery(): void
    {
        $this->fixtures();
        $this->link($this->nino, 1001);
        $viewing = app(Viewings::class)->schedule($this->deal, now()->addDay(), null, $this->lead);
        $this->nino->notify(new ViewingOutcomeRequest($viewing));
        $row = TelegramMessage::query()->where('notification_type', ViewingOutcomeRequest::class)->firstOrFail();
        $this->rendered($row);

        app(Viewings::class)->recordOutcome($viewing, ViewingOutcome::Success, $this->nino);

        $this->assertNull(ViewingOutcomeRequest::fromTelegramPayload($row->notification_payload));
    }

    public function test_outcome_request_skipped_if_deal_closed(): void
    {
        $this->fixtures();
        $viewing = new Viewing(['deal_id' => $this->deal->id, 'scheduled_at' => now()->subHour(), 'scheduled_set_at' => now()->subDay()]);
        $viewing->save();
        $this->assertNotNull(ViewingOutcomeRequest::fromTelegramPayload(['viewing_id' => $viewing->id]));

        $this->deal->forceFill(['status' => DealStatus::Lost])->save();

        $this->assertNull(ViewingOutcomeRequest::fromTelegramPayload(['viewing_id' => $viewing->id]));
    }

    public function test_demo_sends_no_personal_telegram(): void
    {
        $this->seed(OrgDemoSeeder::class);
        $listings = [RealEstateFake::listing(['id' => 101, 'cluster' => ['id' => 9, 'listings_count' => 2, 'phones_e164' => [], 'listings' => [
            ['id' => 102, 'source' => 'myhome', 'is_primary' => false, 'seller' => ['is_owner' => true, 'is_agency' => false, 'agency_name' => null], 'contact' => ['phone_e164' => null]],
        ]]])];
        foreach ([103, 104, 105, 106, 107, 108] as $id) {
            $listings[] = RealEstateFake::listing(['id' => $id]);
        }
        $listings[] = RealEstateFake::listing(['id' => 109, 'deal_type' => ['id' => 2, 'slug' => 'rent', 'title' => 'Сдаётся']]);
        RealEstateFake::fake([RealEstateFake::page($listings)]);
        TelegramMessage::query()->delete();
        $chat = 5000;
        foreach (User::query()->get() as $user) {
            $this->link($user, $chat++);
        }

        app(CrmDemo::class)->seed();

        $this->assertSame(0, TelegramMessage::query()->count());
    }

    public function test_telegram_failure_does_not_break_viewing(): void
    {
        $this->fixtures();
        Exceptions::fake();
        $this->link($this->nino, 1001);
        $this->mock(NotificationDispatcher::class, fn ($m) => $m->shouldReceive('send')->andThrow(new RuntimeException('channel down')));

        $viewing = app(Viewings::class)->schedule($this->deal, now()->addDay(), null, $this->lead);
        app(Viewings::class)->reschedule($viewing, now()->addDays(2), $this->lead);

        $this->assertDatabaseHas('viewings', ['id' => $viewing->id]);
        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'channel down');
    }

    /** Уведомление -> payload -> восстановление -> текст: так делает джоба. */
    private function roundTrip(Notification&ToTelegram $n, User $to): ?string
    {
        $payload = json_decode(json_encode($n->telegramPayload()), true);
        $this->assertStringNotContainsString('599123456', json_encode($payload));

        return $n::fromTelegramPayload($payload)?->toTelegram($to)?->html;
    }

    public function test_task_assigned_round_trip_without_body(): void
    {
        $this->fixtures();
        $task = app(Tasks::class)->create($this->lead, $this->nino, 'Call Zurabishvili +995599123456', now()->addDay());
        $n = new TaskAssigned($task, $this->lead);

        $html = $this->roundTrip($n, $this->nino);

        $this->assertNotNull($html);
        $this->assertStringContainsString($this->lead->name, $html);
        $this->assertStringNotContainsString('Zurabishvili', $html);
        $this->assertStringNotContainsString('599123456', $html);
        $this->assertStringContainsString('href="', $html);

        $task->update(['status' => 'done']);
        $this->assertNull($this->roundTrip($n, $this->nino));
    }

    public function test_object_closed_round_trip_resolves_name_at_render(): void
    {
        $this->fixtures();
        $object = ListingObject::query()->firstOrFail();
        $object->forceFill(['title' => 'Flat on Rustaveli'])->save();
        $n = new ObjectClosed($object, 'fake', $this->nino);

        $this->assertSame(['object_id' => $object->id, 'reason' => 'fake', 'closer_id' => $this->nino->id], $n->telegramPayload());
        $html = $this->roundTrip($n, $this->nino);

        $this->assertStringContainsString('Flat on Rustaveli', $html);
        $this->assertStringContainsString($this->nino->name, $html);
        $anon = $this->roundTrip(new ObjectClosed($object, 'fake', null), $this->lead);
        $this->assertStringNotContainsString($this->nino->name, $anon);
    }

    public function test_viewing_reminder_round_trip_and_skips(): void
    {
        $this->fixtures();
        $viewing = new Viewing(['deal_id' => $this->deal->id, 'scheduled_at' => now()->addDay(), 'scheduled_set_at' => now()->subDay()]);
        $viewing->save();

        foreach ([ViewingReminder::BEFORE_24H, ViewingReminder::BEFORE_2H] as $kind) {
            $html = $this->roundTrip(new ViewingReminder($viewing, $kind), $this->nino);
            $this->assertStringContainsString('#41', $html);
            $this->assertStringNotContainsString('Zurabishvili', $html);
        }

        foreach ([ViewingReminder::BEFORE, ViewingReminder::DAY_OF, ViewingReminder::OVERDUE] as $legacy) {
            $this->assertNull($this->roundTrip(new ViewingReminder($viewing, $legacy), $this->nino));
        }

        $this->deal->forceFill(['status' => DealStatus::Lost])->save();
        $this->assertNull($this->roundTrip(new ViewingReminder($viewing, ViewingReminder::BEFORE_2H), $this->nino));

        $this->deal->forceFill(['status' => DealStatus::Open])->save();
        $viewing->update(['outcome' => ViewingOutcome::Success, 'outcome_at' => now()]);
        $this->assertNull($this->roundTrip(new ViewingReminder($viewing, ViewingReminder::BEFORE_2H), $this->nino));
    }

    public function test_one_recipient_failure_does_not_skip_the_other(): void
    {
        $this->fixtures();
        Exceptions::fake();
        $calls = [];
        $this->mock(NotificationDispatcher::class, function ($m) use (&$calls): void {
            $m->shouldReceive('send')->andReturnUsing(function ($users) use (&$calls): void {
                $calls[] = $users->id ?? collect($users)->first()->id;
                if (count($calls) === 1) {
                    throw new RuntimeException('first fails');
                }
            });
        });

        app(Viewings::class)->schedule($this->deal, now()->addDay(), null, $this->lead);

        $this->assertCount(2, $calls);
    }
}
