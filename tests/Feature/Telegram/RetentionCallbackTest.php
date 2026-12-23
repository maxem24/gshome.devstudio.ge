<?php

namespace Tests\Feature\Telegram;

use App\Enums\ClientTag;
use App\Enums\Direction;
use App\Models\Client;
use App\Models\Company;
use App\Models\RetentionCheck;
use App\Models\User;
use App\Notifications\RetentionQuestion;
use App\Retention\RetentionChecks;
use App\Retention\RetentionMode;
use App\Telegram\UpdateHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RetentionCallbackTest extends TestCase
{
    use RefreshDatabase;

    private const CHAT = 7001;

    private User $nino;

    private User $giorgi;

    private Client $client;

    private RetentionCheck $check;

    protected function setUp(): void
    {
        parent::setUp();
        config(['telegram.token' => 'tok']);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => true])]);
        $lead = User::factory()->teamLead(Company::factory()->create(), Direction::Rent)->create();
        $this->nino = User::factory()->agent($lead)->create();
        $this->giorgi = User::factory()->agent($lead)->create();
        $this->nino->forceFill(['telegram_chat_id' => self::CHAT])->save();
        $this->giorgi->forceFill(['telegram_chat_id' => 7002])->save();
        RetentionMode::set(RetentionMode::ASK);
        $this->client = $this->client([ClientTag::Tenant->value]);
        $this->travel(15)->days();
        $this->check = app(RetentionChecks::class)->open($this->client) ?? $this->fail('Вопрос не открылся.');
    }

    /** @param  list<string>  $tags */
    private function client(array $tags): Client
    {
        return Client::factory()->create(['tags' => $tags, 'created_by' => $this->nino->id, 'retention_touched_at' => now(), 'retention_touched_by' => $this->nino->id]);
    }

    private function press(string $answer, int $from = self::CHAT, ?int $check = null): string
    {
        app(UpdateHandler::class)->handle(['callback_query' => [
            'id' => 'cb1', 'data' => 'rt:'.($check ?? $this->check->id).':'.$answer, 'from' => ['id' => $from],
            'message' => ['message_id' => 99, 'chat' => ['id' => $from]],
        ]]);
        $sent = Http::recorded(fn (Request $r) => str_contains($r->url(), '/answerCallbackQuery'))->last();
        $this->assertNotNull($sent);

        return (string) $sent[0]['text'];
    }

    private function edits(): int
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), '/editMessageText'))->count();
    }

    public function test_buttons_record_the_answer(): void
    {
        $locale = $this->nino->locale->value;
        $this->assertSame(__('retention.saved.snooze', [], $locale), $this->press('snooze'));
        $this->assertSame(1, $this->check->refresh()->snoozes);
        $this->assertSame(__('retention.forbidden', [], $locale), $this->press('snooze')); // второе нажатие в тот же день
        $this->assertSame(1, $this->check->refresh()->snoozes);
        $this->assertSame(__('retention.saved.gone', [], $locale), $this->press('gone'));
        $this->assertSame('gone', $this->check->refresh()->status);
        $this->assertSame(__('retention.saved.still', [], $locale), $this->press('still'));
        $this->assertSame('closed', $this->check->refresh()->status);
        $this->assertSame(3, $this->edits());
    }

    public function test_old_button_changes_nothing(): void
    {
        $this->press('still');
        $touched = $this->client->fresh()?->retention_touched_at?->toIso8601String();
        $this->travel(2)->days();

        $this->assertSame(__('retention.closed', [], $this->nino->locale->value), $this->press('still'));
        $this->assertSame($touched, $this->client->fresh()?->retention_touched_at?->toIso8601String());
    }

    public function test_stranger_unlinked_and_garbage_are_refused(): void
    {
        $this->assertSame(__('retention.forbidden', [], $this->giorgi->locale->value), $this->press('gone', 7002));
        $this->assertSame(__('telegram.outcome.not_linked'), $this->press('gone', 9999));
        $this->assertSame(__('telegram.unknown'), $this->press('delete'));
        $this->assertSame(__('telegram.unknown'), $this->press('still', check: 999999));
        $this->assertSame('waiting', $this->check->refresh()->status);
        $this->assertSame(0, $this->edits());
    }

    public function test_message_buttons_follow_the_state(): void
    {
        $buttons = fn (): array => array_map(fn (array $row): string => explode(':', $row[0]['callback_data'])[2], (new RetentionQuestion($this->check))->toTelegram($this->nino)->inlineKeyboard ?? []);
        $this->assertSame(['still', 'snooze', 'gone'], $buttons());

        $this->check->update(['snoozes' => 3]);
        $this->assertSame(['still', 'gone'], $buttons());

        $this->press('still');
        $this->assertNull((new RetentionQuestion($this->check))->toTelegram($this->nino)); // отложенное в очереди не уходит
    }

    public function test_untagged_client_has_no_still_button(): void
    {
        $client = $this->client([]);
        $this->travel(15)->days();
        $check = app(RetentionChecks::class)->open($client);
        $this->assertNotNull($check);

        $this->assertSame(__('retention.closed', [], $this->nino->locale->value), $this->press('still', check: $check->id));
        $this->assertSame('waiting', $check->refresh()->status);
    }
}
