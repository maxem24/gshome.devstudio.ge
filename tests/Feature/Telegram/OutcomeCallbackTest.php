<?php

namespace Tests\Feature\Telegram;

use App\Crm\Deals;
use App\Crm\Journal;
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
use App\Telegram\OutcomeCallback;
use App\Telegram\UpdateHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\RealEstateFake;
use Tests\TestCase;

class OutcomeCallbackTest extends TestCase
{
    use RefreshDatabase;

    private const CHAT = 7001;

    private User $lead;

    private User $nino;

    private Deal $deal;

    private Viewing $viewing;

    protected function setUp(): void
    {
        parent::setUp();
        config(['telegram.token' => 'tok']);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => true])]);

        $this->lead = User::factory()->teamLead(Company::factory()->create(), Direction::Sale)->create();
        $this->nino = User::factory()->agent($this->lead)->create();
        $this->nino->forceFill(['telegram_chat_id' => self::CHAT])->save();
        $listing = Listing::fromApi(RealEstateFake::listing([
            'id' => 41,
            'deal_type' => ['id' => 1, 'slug' => 'sale', 'title' => 'sale'],
        ]), 'ru');
        $pin = app(Pins::class)->take($listing, $this->nino);
        $this->deal = app(Deals::class)->open($pin, Client::factory()->create(), $this->nino);
        $this->viewing = app(Viewings::class)->schedule($this->deal, now()->addDay(), null, $this->nino);
    }

    /** @return array<string, mixed> */
    private function press(string $data, int $from = self::CHAT): array
    {
        return ['id' => 'cb1', 'data' => $data, 'from' => ['id' => $from], 'message' => ['message_id' => 99, 'chat' => ['id' => $from]]];
    }

    private function handle(string $data, int $from = self::CHAT): void
    {
        app(OutcomeCallback::class)->handle($this->press($data, $from));
    }

    private function answerText(): string
    {
        $sent = Http::recorded(fn (Request $r) => str_contains($r->url(), '/answerCallbackQuery'))->last();
        $this->assertNotNull($sent);

        return (string) $sent[0]['text'];
    }

    private function edits(): int
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), '/editMessageText'))->count();
    }

    private function journalCount(): int
    {
        return Activity::query()->where('event', Journal::VIEWING_OUTCOME)->count();
    }

    public function test_button_records_outcome_and_journals_once(): void
    {
        $this->handle("vo:{$this->viewing->id}:success");

        $this->assertSame(ViewingOutcome::Success, $this->viewing->fresh()->outcome);
        $this->assertSame(1, $this->journalCount());
        $this->assertSame(1, $this->edits());
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/editMessageText')
            && $r['message_id'] === 99
            && str_contains($r['text'], __('gshome.crm.viewing_outcome.success'))
            && ! isset($r['reply_markup']['inline_keyboard'][0]));
        $this->assertSame(__('telegram.outcome.saved', ['outcome' => __('gshome.crm.viewing_outcome.success')]), $this->answerText());
    }

    public function test_another_meeting_adds_assign_link(): void
    {
        $this->handle("vo:{$this->viewing->id}:another_meeting");

        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/editMessageText') && str_contains($r['text'], 'href='));
    }

    public function test_second_press_says_already(): void
    {
        $this->handle("vo:{$this->viewing->id}:success");
        $this->handle("vo:{$this->viewing->id}:disliked");

        $this->assertSame(ViewingOutcome::Success, $this->viewing->fresh()->outcome);
        $this->assertSame(1, $this->journalCount());
        $this->assertStringContainsString(__('gshome.crm.viewing_outcome.success'), $this->answerText());
        $this->assertSame(__('telegram.outcome.already', ['outcome' => __('gshome.crm.viewing_outcome.success')]), $this->answerText());
    }

    public function test_panel_then_button_says_already(): void
    {
        app(Viewings::class)->recordOutcome($this->viewing, ViewingOutcome::Disliked, $this->nino);
        $this->handle("vo:{$this->viewing->id}:success");

        $this->assertSame(ViewingOutcome::Disliked, $this->viewing->fresh()->outcome);
        $this->assertSame(1, $this->journalCount());
        $this->assertSame(__('telegram.outcome.already', ['outcome' => __('gshome.crm.viewing_outcome.disliked')]), $this->answerText());
    }

    public function test_panel_can_still_correct_outcome(): void
    {
        $viewings = app(Viewings::class);
        $viewings->recordOutcome($this->viewing, ViewingOutcome::Disliked, $this->nino);
        $viewings->recordOutcome($this->viewing->fresh(), ViewingOutcome::Success, $this->nino);

        $this->assertSame(ViewingOutcome::Success, $this->viewing->fresh()->outcome);
        $this->assertSame(2, $this->journalCount());
    }

    public function test_not_deal_manager_is_forbidden(): void
    {
        $other = User::factory()->teamLead(Company::factory()->create(), Direction::Sale)->create();
        $other->forceFill(['telegram_chat_id' => 7002])->save();

        $this->handle("vo:{$this->viewing->id}:success", 7002);

        $this->assertNull($this->viewing->fresh()->outcome);
        $this->assertSame(0, $this->edits());
        $this->assertSame(__('telegram.outcome.forbidden'), $this->answerText());
    }

    public function test_closed_deal_says_closed_not_500(): void
    {
        app(Deals::class)->lose($this->deal, 'no money', $this->nino);

        $this->handle("vo:{$this->viewing->id}:success");

        $this->assertNull($this->viewing->fresh()->outcome);
        $this->assertSame(__('telegram.outcome.deal_closed'), $this->answerText());
    }

    public function test_archived_company_user_cannot_press(): void
    {
        $this->lead->company->update(['archived_at' => now()]);

        $this->handle("vo:{$this->viewing->id}:success");

        $this->assertNull($this->viewing->fresh()->outcome);
        $this->assertSame(__('telegram.outcome.not_linked'), $this->answerText());
    }

    public function test_unlinked_chat_is_not_linked(): void
    {
        $this->handle("vo:{$this->viewing->id}:success", 9999);

        $this->assertNull($this->viewing->fresh()->outcome);
        $this->assertSame(__('telegram.outcome.not_linked'), $this->answerText());
    }

    public function test_unknown_payload_ignored(): void
    {
        foreach (['x', 'vo:abc:success', "vo:{$this->viewing->id}:bogus", 'vo:999999:success', 'vo:1'] as $data) {
            $this->handle($data);
        }

        $this->assertNull($this->viewing->fresh()->outcome);
        $this->assertSame(0, $this->edits());
        $this->assertSame(__('telegram.unknown'), $this->answerText());
    }

    public function test_dispatched_through_webhook_update_handler(): void
    {
        app(UpdateHandler::class)->handle(['callback_query' => $this->press("vo:{$this->viewing->id}:negotiating")]);

        $this->assertSame(ViewingOutcome::Negotiating, $this->viewing->fresh()->outcome);
    }
}
