<?php

namespace Tests\Feature\Telegram;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PollTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['telegram.token' => 'tok', 'telegram.username' => 'gshome_test_bot', 'telegram.webhook_secret' => 'abc']);
    }

    public function test_once_fetches_and_handles_updates(): void
    {
        $user = User::factory()->teamLead()->create(['telegram_chat_id' => 555]);
        Http::fake([
            'api.telegram.org/*/getUpdates' => Http::response(['ok' => true, 'result' => [
                ['update_id' => 7, 'message' => ['message_id' => 1, 'text' => '/stop', 'chat' => ['id' => 555, 'type' => 'private'], 'from' => ['id' => 555]]],
            ]]),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]]),
        ]);

        $this->artisan('telegram:poll', ['--once' => true])->assertSuccessful();

        $this->assertNull($user->refresh()->telegram_chat_id);
        $this->assertSame(8, Cache::get('tg:poll:offset'));

        $this->artisan('telegram:poll', ['--once' => true])->assertSuccessful();
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/getUpdates') && (int) $r['offset'] === 8);
    }

    public function test_without_token_fails(): void
    {
        config(['telegram.token' => '']);

        $this->artisan('telegram:poll', ['--once' => true])->assertFailed();
    }
}
