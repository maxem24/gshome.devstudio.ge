<?php

namespace Tests\Feature\Telegram;

use App\Jobs\DeliverTelegramMessage;
use App\Models\Company;
use App\Models\TelegramMessage;
use App\Models\User;
use App\Notifications\Channels\TelegramChannel;
use App\Org\UserLifecycle;
use App\Telegram\Contracts\ToTelegram;
use App\Telegram\Delivery;
use App\Telegram\OutgoingMessage;
use App\Telegram\Telegram;
use App\Telegram\TelegramError;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

class DeliveryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['telegram.token' => 'test-token']);
    }

    private function linkedUser(int $chat = 1001): User
    {
        $user = User::factory()->teamLead()->create();
        $user->forceFill(['telegram_chat_id' => $chat])->save();

        return $user;
    }

    private function personalRow(User $user, string $type = DeliveryProbe::class): TelegramMessage
    {
        return TelegramMessage::query()->create([
            'kind' => TelegramMessage::KIND_PERSONAL,
            'user_id' => $user->id,
            'chat_id' => $user->telegram_chat_id,
            'notification_type' => $type,
            'notification_payload' => ['id' => 5],
        ]);
    }

    private function deliver(TelegramMessage $row, ?int &$released = null): void
    {
        app(Delivery::class)->deliver(
            $row,
            fn () => new OutgoingMessage('<b>Hello 599123456</b>'),
            function (int $seconds) use (&$released): void {
                $released = $seconds;
            },
        );
    }

    public function test_sent_row_not_sent_again(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 77]])]);
        $row = $this->personalRow($this->linkedUser());

        $this->deliver($row);
        $this->deliver($row);

        Http::assertSentCount(1);
        $this->assertSame(TelegramMessage::SENT, $row->fresh()->status);
        $this->assertSame(77, $row->fresh()->message_id);
    }

    public function test_rate_limit_releases_with_retry_after(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'parameters' => ['retry_after' => 7]], 429)]);
        $row = $this->personalRow($this->linkedUser());

        $this->deliver($row, $released);

        $this->assertSame(7, $released);
        $this->assertSame(TelegramMessage::PENDING, $row->fresh()->status);
    }

    public function test_migrated_chat_updates_and_retries(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'parameters' => ['migrate_to_chat_id' => -100555]], 400)]);
        $company = Company::factory()->create();
        $company->forceFill(['telegram_chat_id' => -500])->save();
        $row = TelegramMessage::query()->create(['kind' => TelegramMessage::KIND_COMPANY, 'company_id' => $company->id, 'chat_id' => -500]);

        $this->deliver($row, $released);

        $this->assertSame(1, $released);
        $this->assertSame(-100555, $row->fresh()->chat_id);
        $this->assertSame(-100555, $company->fresh()->telegram_chat_id);
        $this->assertSame(TelegramMessage::PENDING, $row->fresh()->status);
    }

    public function test_chat_gone_unlinks_and_fails(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => false], 403)]);
        $user = $this->linkedUser();
        $row = $this->personalRow($user);

        $this->deliver($row);

        $this->assertSame(TelegramMessage::FAILED, $row->fresh()->status);
        $this->assertNull($user->fresh()->telegram_chat_id);
        $this->assertSame(1, $user->notifications()->count());
    }

    public function test_bad_request_fails_without_retry(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'description' => 'Bad Request: message is too long'], 400)]);
        $row = $this->personalRow($this->linkedUser());

        $this->deliver($row, $released);

        $this->assertNull($released);
        $this->assertSame(TelegramMessage::FAILED, $row->fresh()->status);
    }

    public function test_network_error_counts_failure_and_throws(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response('x', 500)]);
        $row = $this->personalRow($this->linkedUser());

        try {
            $this->deliver($row);
            $this->fail('exception expected');
        } catch (TelegramError $e) {
            $this->assertSame(TelegramError::OTHER, $e->kind);
        }

        $this->assertSame(1, $row->fresh()->api_failures);
        $this->assertSame(TelegramMessage::PENDING, $row->fresh()->status);
    }

    public function test_delayed_message_not_sent_after_password_change(): void
    {
        Http::fake();
        $user = $this->linkedUser();
        $row = $this->personalRow($user);

        UserLifecycle::changePassword($user, 'a-new-password-123');
        $this->deliver($row);

        Http::assertNothingSent();
        $this->assertSame(TelegramMessage::SKIPPED, $row->fresh()->status);
    }

    public function test_company_message_skipped_after_chat_relinked(): void
    {
        Http::fake();
        $company = Company::factory()->create();
        $company->forceFill(['telegram_chat_id' => -500])->save();
        $row = TelegramMessage::query()->create(['kind' => TelegramMessage::KIND_COMPANY, 'company_id' => $company->id, 'chat_id' => -500]);
        $company->forceFill(['telegram_chat_id' => -600])->save();

        $this->deliver($row);

        Http::assertNothingSent();
        $this->assertSame(TelegramMessage::SKIPPED, $row->fresh()->status);
    }

    public function test_payload_has_no_message_text(): void
    {
        Queue::fake();
        $user = $this->linkedUser();

        $user->notify(new DeliveryProbe(5));

        $row = TelegramMessage::query()->sole();
        $raw = (string) \DB::table('telegram_messages')->value('notification_payload');
        $this->assertSame(['id' => 5], $row->notification_payload);
        $this->assertStringNotContainsString('<b>', $raw);
        $this->assertStringNotContainsString('599123456', $raw);
        Queue::assertPushedOn('telegram', DeliverTelegramMessage::class, function (DeliverTelegramMessage $job): bool {
            $serialized = serialize($job);

            return ! str_contains($serialized, '<b>') && ! str_contains($serialized, '599123456');
        });
    }

    public function test_job_renders_personal_message_from_payload(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 9]])]);
        $row = $this->personalRow($this->linkedUser());

        (new DeliverTelegramMessage($row->id))->handle(app(Delivery::class));

        Http::assertSent(fn ($r) => $r['text'] === '<b>probe 5</b>');
        $this->assertSame(TelegramMessage::SENT, $row->fresh()->status);
    }

    public function test_job_skips_when_notification_no_longer_relevant(): void
    {
        Http::fake();
        $row = $this->personalRow($this->linkedUser());
        $row->forceFill(['notification_payload' => ['id' => 0]])->save();

        (new DeliverTelegramMessage($row->id))->handle(app(Delivery::class));

        Http::assertNothingSent();
        $this->assertSame(TelegramMessage::SKIPPED, $row->fresh()->status);
    }

    public function test_job_sends_test_kind(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 3]])]);
        $row = TelegramMessage::query()->create(['kind' => TelegramMessage::KIND_TEST, 'chat_id' => 42]);

        (new DeliverTelegramMessage($row->id))->handle(app(Delivery::class));

        Http::assertSent(fn ($r) => $r['chat_id'] === 42 && $r['text'] !== '');
        $this->assertSame(TelegramMessage::SENT, $row->fresh()->status);
    }

    public function test_job_options(): void
    {
        $job = new DeliverTelegramMessage(1);

        $this->assertSame('telegram', $job->queue);
        $this->assertSame(3, $job->maxExceptions);
        $this->assertSame([10, 60, 300], $job->backoff());
        $this->assertEqualsWithDelta(now()->addMinutes(60)->getTimestamp(), $job->retryUntil()->getTimestamp(), 2);
    }

    public function test_channel_failure_does_not_throw(): void
    {
        Exceptions::fake();
        $user = $this->linkedUser();
        $this->mock(Dispatcher::class, fn ($m) => $m->shouldReceive('dispatch')->andThrow(new RuntimeException('redis down')));

        app(TelegramChannel::class)->send($user, new DeliveryProbe(5));

        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'redis down');
        $row = TelegramMessage::query()->sole();
        $this->assertSame(TelegramMessage::FAILED, $row->status);
        $this->assertSame('enqueue failed', $row->error);
    }

    public function test_muted_creates_nothing(): void
    {
        Queue::fake();
        $user = $this->linkedUser();

        Telegram::muted(fn () => $user->notify(new DeliveryProbe(5)));

        $this->assertSame(0, TelegramMessage::query()->count());
        Queue::assertNothingPushed();
        $this->assertFalse(Telegram::isMuted());
    }

    public function test_muted_restores_after_exception(): void
    {
        try {
            Telegram::muted(fn () => throw new RuntimeException('x'));
        } catch (RuntimeException) {
        }

        $this->assertFalse(Telegram::isMuted());
    }

    public function test_channel_ignores_unlinked_user_and_disabled_bot(): void
    {
        Queue::fake();
        $unlinked = User::factory()->teamLead()->create();
        $unlinked->notify(new DeliveryProbe(5));

        config(['telegram.token' => null]);
        $this->linkedUser(2002)->notify(new DeliveryProbe(5));

        $this->assertSame(0, TelegramMessage::query()->count());
    }
}

final class DeliveryProbe extends Notification implements ToTelegram
{
    public function __construct(public int $itemId) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return [TelegramChannel::class];
    }

    public function toTelegram(User $notifiable): ?OutgoingMessage
    {
        return $this->itemId === 0 ? null : new OutgoingMessage('<b>probe '.$this->itemId.'</b>');
    }

    public static function fromTelegramPayload(array $payload): ?static
    {
        $id = (int) ($payload['id'] ?? 0);

        return $id === 0 ? null : new self($id);
    }

    public function telegramPayload(): array
    {
        return ['id' => $this->itemId];
    }
}
