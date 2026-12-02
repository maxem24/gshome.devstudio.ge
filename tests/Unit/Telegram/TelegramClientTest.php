<?php

namespace Tests\Unit\Telegram;

use App\Telegram\OutgoingMessage;
use App\Telegram\TelegramClient;
use App\Telegram\TelegramError;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TelegramClientTest extends TestCase
{
    private const TOKEN = '123:SECRET-TOKEN';

    protected function setUp(): void
    {
        parent::setUp();

        config(['telegram.token' => self::TOKEN]);
    }

    private function send(): int
    {
        return (new TelegramClient)->sendMessage(-100, new OutgoingMessage('hi'));
    }

    private function sendError(): TelegramError
    {
        try {
            $this->send();
        } catch (TelegramError $e) {
            return $e;
        }

        $this->fail('TelegramError expected');
    }

    public function test_send_returns_message_id(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 55]])]);

        $keyboard = [[['text' => 'A', 'callback_data' => 'a']]];
        $id = (new TelegramClient)->sendMessage(-100, new OutgoingMessage('<b>hi</b>', $keyboard));

        $this->assertSame(55, $id);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/bot'.self::TOKEN.'/sendMessage')
            && $r['chat_id'] === -100
            && $r['parse_mode'] === 'HTML'
            && $r['link_preview_options'] === ['is_disabled' => true]
            && $r['reply_markup'] === ['inline_keyboard' => $keyboard]);
    }

    public function test_429_is_rate_limited_with_retry_after(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'parameters' => ['retry_after' => 7]], 429)]);

        $e = $this->sendError();

        $this->assertSame('rate_limited', $e->kind);
        $this->assertSame(7, $e->retryAfter);
        $this->assertSame('Telegram sendMessage failed: 429', $e->getMessage());
    }

    public function test_403_is_chat_gone(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'description' => 'Forbidden: bot was blocked by the user'], 403)]);

        $this->assertSame('chat_gone', $this->sendError()->kind);
    }

    public function test_400_chat_not_found_is_chat_gone(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'description' => 'Bad Request: chat not found'], 400)]);

        $this->assertSame('chat_gone', $this->sendError()->kind);
    }

    public function test_migrate_has_new_chat_id(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'parameters' => ['migrate_to_chat_id' => -1001234]], 400)]);

        $e = $this->sendError();

        $this->assertSame('migrated', $e->kind);
        $this->assertSame(-1001234, $e->newChatId);
    }

    public function test_other_400_is_bad_request(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'description' => "Bad Request: can't parse entities"], 400)]);

        $this->assertSame('bad_request', $this->sendError()->kind);
    }

    public function test_500_is_other(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response('oops SECRET body', 500)]);

        $e = $this->sendError();

        $this->assertSame('other', $e->kind);
        $this->assertStringNotContainsString('SECRET', $e->getMessage());
    }

    public function test_connection_failure_is_network_without_token(): void
    {
        Http::fake(fn () => throw new ConnectionException('cURL error 28 for https://api.telegram.org/bot'.self::TOKEN.'/sendMessage'));

        $e = $this->sendError();

        $this->assertSame('network', $e->kind);
        $this->assertNull($e->getPrevious());
        $this->assertStringNotContainsString('SECRET-TOKEN', $e->getMessage());
        $this->assertStringNotContainsString('api.telegram.org', $e->getMessage());
        $this->assertSame('Telegram sendMessage failed: network', $e->getMessage());
    }

    public function test_get_updates_returns_result(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => [['update_id' => 1], ['update_id' => 2]]])]);

        $this->assertSame([['update_id' => 1], ['update_id' => 2]], (new TelegramClient)->getUpdates(1, 0));
    }

    public function test_edit_answer_and_webhook_calls(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => true])]);
        $client = new TelegramClient;

        $client->editMessageText(-100, 5, new OutgoingMessage('x'));
        $client->answerCallbackQuery('cb', 'done', true);
        $client->setWebhook('https://x.test/telegram/webhook', 'sec', ['message']);

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/editMessageText') && $r['message_id'] === 5);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/answerCallbackQuery') && $r['show_alert'] === true);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/setWebhook') && $r['secret_token'] === 'sec' && $r['allowed_updates'] === ['message']);
    }

    public function test_disabled_without_token(): void
    {
        config(['telegram.token' => '']);
        Http::fake();

        $client = new TelegramClient;

        $this->assertFalse($client->enabled());
        $this->expectException(TelegramError::class);
        try {
            $client->sendMessage(1, new OutgoingMessage('x'));
        } finally {
            Http::assertNothingSent();
        }
    }
}
