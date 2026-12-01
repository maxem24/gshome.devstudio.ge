<?php

namespace Tests\Feature\Telegram;

use App\Models\Company;
use App\Models\User;
use App\Telegram\Linking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class WebhookTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-secret_123';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'telegram.token' => 'tok', 'telegram.username' => 'gshome_test_bot',
            'telegram.webhook_secret' => self::SECRET, 'telegram.link_ttl_minutes' => 15,
        ]);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
    }

    /** @param  array<string, mixed>  $update */
    private function hook(array $update, ?string $secret = self::SECRET): TestResponse
    {
        return $this->postJson(route('telegram.webhook'), $update, $secret === null ? [] : ['X-Telegram-Bot-Api-Secret-Token' => $secret]);
    }

    private function codeFrom(string $url): string
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return (string) ($query['start'] ?? $query['startgroup']);
    }

    /** @return array<string, mixed> */
    private function startUpdate(int $id, string $text, int $chatId = 555): array
    {
        return ['update_id' => $id, 'message' => [
            'message_id' => 1, 'text' => $text,
            'chat' => ['id' => $chatId, 'type' => 'private'], 'from' => ['id' => $chatId, 'username' => 'bob'],
        ]];
    }

    private function sentTexts(): int
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), '/sendMessage'))->count();
    }

    public function test_wrong_or_missing_secret_is_403(): void
    {
        $this->hook(['update_id' => 1], 'wrong')->assertForbidden();
        $this->hook(['update_id' => 2], null)->assertForbidden();
        $this->hook(['update_id' => 3], '')->assertForbidden();
    }

    public function test_empty_configured_secret_is_403(): void
    {
        config(['telegram.webhook_secret' => '']);

        $this->hook(['update_id' => 1], '')->assertForbidden();
        $this->hook(['update_id' => 2], null)->assertForbidden();
    }

    public function test_start_with_code_links_user(): void
    {
        $user = User::factory()->teamLead()->create();
        $code = $this->codeFrom(Linking::userLinkUrl($user));

        $this->hook($this->startUpdate(10, '/start@gshome_test_bot '.$code))->assertOk();

        $this->assertSame(555, $user->refresh()->telegram_chat_id);
        $this->assertSame(1, $this->sentTexts());
    }

    public function test_start_with_plain_code_links_user(): void
    {
        $user = User::factory()->teamLead()->create();
        $code = $this->codeFrom(Linking::userLinkUrl($user));

        $this->hook($this->startUpdate(11, '/start '.$code))->assertOk();

        $this->assertSame(555, $user->refresh()->telegram_chat_id);
    }

    public function test_start_without_code_hints(): void
    {
        $this->hook($this->startUpdate(12, '/start'))->assertOk();

        $this->assertSame(1, $this->sentTexts());
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/sendMessage') && $r['text'] === __('telegram.link.hint'));
    }

    public function test_bad_code_replies_expired(): void
    {
        $this->hook($this->startUpdate(13, '/start nope'))->assertOk();

        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/sendMessage') && $r['text'] === __('telegram.link.expired'));
    }

    public function test_stop_unlinks_user(): void
    {
        $user = User::factory()->teamLead()->create(['telegram_chat_id' => 555]);

        $this->hook($this->startUpdate(14, '/stop'))->assertOk();

        $this->assertNull($user->refresh()->telegram_chat_id);
    }

    public function test_duplicate_update_ignored(): void
    {
        $this->hook($this->startUpdate(20, '/start'))->assertOk();
        $this->hook($this->startUpdate(20, '/start'))->assertOk();

        $this->assertSame(1, $this->sentTexts());
    }

    public function test_private_kicked_unlinks_user(): void
    {
        $user = User::factory()->teamLead()->create(['telegram_chat_id' => 555]);

        $this->hook(['update_id' => 30, 'my_chat_member' => [
            'chat' => ['id' => 555, 'type' => 'private'], 'new_chat_member' => ['status' => 'kicked'],
        ]])->assertOk();

        $this->assertNull($user->refresh()->telegram_chat_id);
    }

    public function test_group_kicked_unlinks_company(): void
    {
        $company = Company::factory()->create(['telegram_chat_id' => -100777, 'telegram_chat_title' => 'Team']);
        $other = Company::factory()->create(['telegram_chat_id' => -100888, 'telegram_chat_title' => 'Other']);

        $this->hook(['update_id' => 31, 'my_chat_member' => [
            'chat' => ['id' => -100777, 'type' => 'supergroup'], 'new_chat_member' => ['status' => 'left'],
        ]])->assertOk();

        $this->assertNull($company->refresh()->telegram_chat_id);
        $this->assertSame(-100888, $other->refresh()->telegram_chat_id);
    }

    public function test_member_status_member_changes_nothing(): void
    {
        $company = Company::factory()->create(['telegram_chat_id' => -100777]);

        $this->hook(['update_id' => 32, 'my_chat_member' => [
            'chat' => ['id' => -100777, 'type' => 'supergroup'], 'new_chat_member' => ['status' => 'administrator'],
        ]])->assertOk();

        $this->assertSame(-100777, $company->refresh()->telegram_chat_id);
    }

    public function test_group_migration_moves_chat_id(): void
    {
        $company = Company::factory()->create(['telegram_chat_id' => -4001]);

        $this->hook(['update_id' => 33, 'message' => [
            'message_id' => 5, 'chat' => ['id' => -4001, 'type' => 'group'], 'migrate_to_chat_id' => -1001234,
        ]])->assertOk();

        $this->assertSame(-1001234, $company->refresh()->telegram_chat_id);
    }

    public function test_group_text_ignored(): void
    {
        $user = User::factory()->teamLead()->create(['telegram_chat_id' => 555]);

        $this->hook(['update_id' => 40, 'message' => [
            'message_id' => 5, 'text' => '/stop', 'chat' => ['id' => -100777, 'type' => 'supergroup'], 'from' => ['id' => 555],
        ]])->assertOk();
        $this->hook(['update_id' => 41, 'message' => [
            'message_id' => 6, 'text' => 'hello', 'chat' => ['id' => -100777, 'type' => 'supergroup'], 'from' => ['id' => 555],
        ]])->assertOk();

        $this->assertSame(555, $user->refresh()->telegram_chat_id);
        $this->assertSame(0, $this->sentTexts());
        $this->assertSame(0, Activity::query()->count());
        $this->assertSame(0, DB::table('sessions')->count());
    }

    public function test_webhook_writes_no_session_rows(): void
    {
        config(['session.driver' => 'database']);

        $this->hook($this->startUpdate(80, '/start'))->assertOk();
        $this->hook($this->startUpdate(81, '/start'), 'wrong')->assertForbidden();
        $this->hook($this->startUpdate(82, '/start'), null)->assertForbidden();

        $this->assertSame(0, DB::table('sessions')->count());
    }

    public function test_callback_query_is_answered(): void
    {
        $this->hook(['update_id' => 50, 'callback_query' => ['id' => 'cb1', 'data' => 'x', 'from' => ['id' => 555]]])->assertOk();

        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/answerCallbackQuery') && $r['callback_query_id'] === 'cb1');
    }

    public function test_garbage_update_is_200(): void
    {
        $this->hook([])->assertOk();
        $this->hook(['update_id' => 'x', 'message' => 'str'])->assertOk();
        $this->hook(['update_id' => 60, 'message' => ['chat' => 'oops', 'text' => ['a']]])->assertOk();
        $this->hook(['update_id' => 61, 'my_chat_member' => 5])->assertOk();
    }

    public function test_telegram_failure_still_returns_200(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => false], 500)]);

        $this->hook($this->startUpdate(70, '/start'))->assertOk();
    }
}
