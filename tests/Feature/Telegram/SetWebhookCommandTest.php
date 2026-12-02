<?php

namespace Tests\Feature\Telegram;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SetWebhookCommandTest extends TestCase
{
    public function test_refuses_without_secret(): void
    {
        config(['telegram.token' => 'tok', 'telegram.webhook_secret' => '']);
        Http::fake();

        $this->artisan('telegram:webhook')->assertFailed();
        Http::assertNothingSent();
    }

    public function test_refuses_bad_secret_characters(): void
    {
        config(['telegram.token' => 'tok', 'telegram.webhook_secret' => 'bad secret!']);
        Http::fake();

        $this->artisan('telegram:webhook')->assertFailed();
        Http::assertNothingSent();
    }

    public function test_sets_webhook(): void
    {
        config(['telegram.token' => 'tok', 'telegram.webhook_secret' => 'good_secret-1']);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => true])]);

        $this->artisan('telegram:webhook')->assertSuccessful();

        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/setWebhook')
            && $r['url'] === route('telegram.webhook')
            && $r['secret_token'] === 'good_secret-1'
            && $r['allowed_updates'] === ['message', 'callback_query', 'my_chat_member']);
    }
}
