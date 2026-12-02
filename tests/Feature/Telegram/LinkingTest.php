<?php

namespace Tests\Feature\Telegram;

use App\Crm\Exceptions\CrmForbidden;
use App\Crm\Journal;
use App\Models\Company;
use App\Models\TelegramLinkCode;
use App\Models\TelegramMessage;
use App\Models\User;
use App\Notifications\CompanyChatChanged;
use App\Notifications\TelegramUnlinked;
use App\Org\UserLifecycle;
use App\Telegram\Linking;
use App\Telegram\LinkResult;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class LinkingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['telegram.username' => 'gshome_test_bot', 'telegram.link_ttl_minutes' => 15]);
    }

    private function codeFrom(string $url): string
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return (string) ($query['start'] ?? $query['startgroup']);
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>} */
    private function privateChat(int $id, string $username = 'someone'): array
    {
        return [['id' => $id, 'type' => 'private'], ['id' => $id, 'username' => $username]];
    }

    private function link(User $user, int $telegramId): void
    {
        [$chat, $from] = $this->privateChat($telegramId);
        $this->assertTrue(Linking::consume($this->codeFrom(Linking::userLinkUrl($user)), $chat, $from)->is(LinkResult::USER_LINKED));
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>} */
    private function group(int $chatId, int $fromId, string $type = 'supergroup'): array
    {
        return [['id' => $chatId, 'type' => $type, 'title' => 'Sales team'], ['id' => $fromId]];
    }

    public function test_user_code_links_private_chat(): void
    {
        $user = User::factory()->teamLead()->create();

        $url = Linking::userLinkUrl($user);
        $this->assertStringStartsWith('https://t.me/gshome_test_bot?start=', $url);
        $code = $this->codeFrom($url);
        $this->assertDatabaseMissing('telegram_link_codes', ['code_hash' => $code]);
        $this->assertDatabaseHas('telegram_link_codes', ['code_hash' => hash('sha256', $code), 'user_id' => $user->id]);

        [$chat, $from] = $this->privateChat(555, 'agent_bob');
        $result = Linking::consume($code, $chat, $from);

        $this->assertTrue($result->is(LinkResult::USER_LINKED));
        $this->assertSame($user->id, $result->user?->id);
        $user->refresh();
        $this->assertSame(555, $user->telegram_chat_id);
        $this->assertSame('agent_bob', $user->telegram_username);
        $this->assertNotNull($user->telegram_linked_at);
        $this->assertTrue($user->canReceiveTelegram());
        $this->assertSame(555, $user->routeNotificationForTelegram());

        $log = Activity::query()->where('event', Journal::TELEGRAM_LINKED)->sole();
        $this->assertSame($user->id, $log->causer_id);
        $this->assertSame($user->id, $log->subject_id);
    }

    public function test_code_is_single_use(): void
    {
        $user = User::factory()->teamLead()->create();
        $code = $this->codeFrom(Linking::userLinkUrl($user));
        [$chat, $from] = $this->privateChat(555);

        $this->assertTrue(Linking::consume($code, $chat, $from)->is(LinkResult::USER_LINKED));

        [$chat2, $from2] = $this->privateChat(777);
        $this->assertTrue(Linking::consume($code, $chat2, $from2)->is(LinkResult::EXPIRED));
        $this->assertSame(555, $user->refresh()->telegram_chat_id);
    }

    public function test_code_expires_after_15_minutes(): void
    {
        $user = User::factory()->teamLead()->create();
        $code = $this->codeFrom(Linking::userLinkUrl($user));
        [$chat, $from] = $this->privateChat(555);

        $this->travel(16)->minutes();

        $this->assertTrue(Linking::consume($code, $chat, $from)->is(LinkResult::EXPIRED));
        $this->assertNull($user->refresh()->telegram_chat_id);
    }

    public function test_unknown_code_is_expired(): void
    {
        [$chat, $from] = $this->privateChat(555);

        $this->assertTrue(Linking::consume('nope', $chat, $from)->is(LinkResult::EXPIRED));
    }

    public function test_user_code_rejected_in_group(): void
    {
        $user = User::factory()->teamLead()->create();
        $code = $this->codeFrom(Linking::userLinkUrl($user));

        [$chat, $from] = $this->group(-100123, 555);
        $this->assertTrue(Linking::consume($code, $chat, $from)->is(LinkResult::WRONG_CHAT_TYPE));
        $this->assertNull($user->refresh()->telegram_chat_id);

        // Не сгорел: в личном чате ещё работает.
        [$chat, $from] = $this->privateChat(555);
        $this->assertTrue(Linking::consume($code, $chat, $from)->is(LinkResult::USER_LINKED));
    }

    public function test_new_code_kills_old_code(): void
    {
        $user = User::factory()->teamLead()->create();
        $old = $this->codeFrom(Linking::userLinkUrl($user));
        $new = $this->codeFrom(Linking::userLinkUrl($user));
        [$chat, $from] = $this->privateChat(555);

        $this->assertTrue(Linking::consume($old, $chat, $from)->is(LinkResult::EXPIRED));
        $this->assertTrue(Linking::consume($new, $chat, $from)->is(LinkResult::USER_LINKED));
    }

    public function test_pending_code_dies_on_password_change(): void
    {
        $user = User::factory()->teamLead()->create();
        $code = $this->codeFrom(Linking::userLinkUrl($user));

        UserLifecycle::changePassword($user, 'new-password-1');

        [$chat, $from] = $this->privateChat(555);
        $this->assertTrue(Linking::consume($code, $chat, $from)->is(LinkResult::EXPIRED));
        $this->assertNull($user->refresh()->telegram_chat_id);
    }

    public function test_same_chat_moves_to_new_account(): void
    {
        $first = User::factory()->teamLead()->create();
        $second = User::factory()->teamLead()->create();
        $this->link($first, 555);

        $this->link($second, 555);

        $this->assertNull($first->refresh()->telegram_chat_id);
        $this->assertSame(555, $second->refresh()->telegram_chat_id);
        $this->assertFalse($first->canReceiveTelegram());
        $this->assertSame(1, Activity::query()->where('event', Journal::TELEGRAM_UNLINKED)->where('subject_id', $first->id)->count());
    }

    public function test_company_code_requires_linked_manager(): void
    {
        $company = Company::factory()->create();
        $manager = User::factory()->companyOwner($company)->create();
        $stranger = User::factory()->agent(User::factory()->teamLead($company)->create())->create();
        $code = $this->codeFrom(Linking::companyLinkUrl($manager, $company));

        // Прислал непривязанный Telegram.
        [$chat, $from] = $this->group(-100123, 999);
        $this->assertTrue(Linking::consume($code, $chat, $from)->is(LinkResult::NOT_ALLOWED));

        // Прислал привязанный, но без права на чат.
        $this->link($stranger, 888);
        [$chat, $from] = $this->group(-100123, 888);
        $this->assertTrue(Linking::consume($code, $chat, $from)->is(LinkResult::NOT_ALLOWED));
        $this->assertNull($company->refresh()->telegram_chat_id);

        // Личный чат для кода компании не годится.
        $this->link($manager, 777);
        $this->assertTrue(Linking::consume($code, ...$this->privateChat(777))->is(LinkResult::WRONG_CHAT_TYPE));

        // Привязанный владелец компании — принимается; код не сгорел от отказов.
        [$chat, $from] = $this->group(-100123, 777);
        $result = Linking::consume($code, $chat, $from);
        $this->assertTrue($result->is(LinkResult::COMPANY_LINKED));
        $this->assertSame(-100123, $company->refresh()->telegram_chat_id);
        $this->assertSame('Sales team', $company->telegram_chat_title);
        $this->assertSame($manager->id, Activity::query()->where('event', Journal::COMPANY_CHAT_LINKED)->sole()->causer_id);
    }

    public function test_manager_from_another_company_cannot_link(): void
    {
        $company = Company::factory()->create();
        $manager = User::factory()->companyOwner($company)->create();
        $foreign = User::factory()->companyOwner()->create();
        $this->link($foreign, 777);
        $code = $this->codeFrom(Linking::companyLinkUrl($manager, $company));

        [$chat, $from] = $this->group(-100123, 777);
        $this->assertTrue(Linking::consume($code, $chat, $from)->is(LinkResult::NOT_ALLOWED));
    }

    public function test_company_link_notifies_company_owners(): void
    {
        $company = Company::factory()->create();
        $owner = User::factory()->companyOwner($company)->create();
        $groupOwner = User::factory()->owner()->create();
        $other = User::factory()->companyOwner()->create();
        $this->link($groupOwner, 777);
        $code = $this->codeFrom(Linking::companyLinkUrl($groupOwner, $company));

        Notification::fake();
        [$chat, $from] = $this->group(-100123, 777);
        Linking::consume($code, $chat, $from);

        Notification::assertSentTo($owner, CompanyChatChanged::class, fn (CompanyChatChanged $n): bool => $n->event === CompanyChatChanged::LINKED && $n->chatTitle === 'Sales team' && $n->byName === $groupOwner->name);
        Notification::assertNotSentTo($other, CompanyChatChanged::class);
    }

    public function test_company_notification_is_in_the_owners_database_bell(): void
    {
        $company = Company::factory()->create();
        $owner = User::factory()->companyOwner($company)->create();
        $this->link($owner, 777);
        $code = $this->codeFrom(Linking::companyLinkUrl($owner, $company));

        [$chat, $from] = $this->group(-100123, 777);
        Linking::consume($code, $chat, $from);

        $this->assertStringContainsString('Sales team', (string) $owner->notifications()->sole()->data['title']);
    }

    public function test_agent_cannot_get_company_link(): void
    {
        $company = Company::factory()->create();
        $agent = User::factory()->agent(User::factory()->teamLead($company)->create())->create();

        $this->expectException(CrmForbidden::class);
        Linking::companyLinkUrl($agent, $company);
    }

    public function test_company_owner_cannot_get_link_for_other_company(): void
    {
        $owner = User::factory()->companyOwner()->create();

        $this->expectException(CrmForbidden::class);
        Linking::companyLinkUrl($owner, Company::factory()->create());
    }

    public function test_change_password_block_archive_unlink(): void
    {
        $actor = User::factory()->owner()->create();
        $this->actingAs($actor);
        $company = Company::factory()->create();

        $a = User::factory()->teamLead($company)->create();
        $b = User::factory()->teamLead($company)->create();
        $c = User::factory()->teamLead($company)->create();
        $this->link($a, 101);
        $this->link($b, 102);
        $this->link($c, 103);

        UserLifecycle::changePassword($a, 'new-password-1');
        UserLifecycle::block($b);
        UserLifecycle::archive($c, null, null);

        foreach ([$a, $b, $c] as $user) {
            $user->refresh();
            $this->assertNull($user->telegram_chat_id);
            $this->assertNull($user->telegram_username);
            $this->assertFalse($user->canReceiveTelegram());
        }
        $this->assertSame(3, Activity::query()->where('event', Journal::TELEGRAM_UNLINKED)->where('causer_id', $actor->id)->count());
    }

    public function test_chat_gone_unlink_rings_the_bell(): void
    {
        $user = User::factory()->teamLead()->create();
        $this->link($user, 101);

        Notification::fake();
        Linking::unlinkUser($user, 'chat_gone');

        Notification::assertSentTo($user, TelegramUnlinked::class);
        $this->assertNull(Activity::query()->where('event', Journal::TELEGRAM_UNLINKED)->sole()->causer_id);
    }

    public function test_manual_unlink_rings_no_bell(): void
    {
        $user = User::factory()->teamLead()->create();
        $this->link($user, 101);

        Notification::fake();
        Linking::unlinkUser($user, 'manual', $user);

        Notification::assertNothingSent();
    }

    public function test_archived_company_people_cannot_receive(): void
    {
        $company = Company::factory()->create();
        $lead = User::factory()->teamLead($company)->create();
        $this->link($lead, 101);
        $company->forceFill(['telegram_chat_id' => -100500])->save();
        $this->assertTrue($lead->refresh()->canReceiveTelegram());
        $this->assertTrue($company->canReceiveTelegram());

        $company->forceFill(['archived_at' => now()])->save();

        $this->assertFalse($lead->refresh()->canReceiveTelegram());
        $this->assertNull($lead->routeNotificationForTelegram());
        $this->assertFalse($company->canReceiveTelegram());
    }

    public function test_unlink_company_ignores_stale_chat_id(): void
    {
        $company = Company::factory()->create(['telegram_chat_id' => -100222, 'telegram_chat_title' => 'New']);
        $owner = User::factory()->companyOwner($company)->create();

        Notification::fake();
        Linking::unlinkCompany($company, 'chat_gone', -100111);

        $this->assertSame(-100222, $company->refresh()->telegram_chat_id);
        Notification::assertNothingSent();

        Linking::unlinkCompany($company, 'chat_gone', -100222);

        $this->assertNull($company->refresh()->telegram_chat_id);
        $this->assertNull($company->telegram_chat_title);
        Notification::assertSentTo($owner, CompanyChatChanged::class, fn (CompanyChatChanged $n): bool => $n->event === CompanyChatChanged::GONE);
        $this->assertSame(1, Activity::query()->where('event', Journal::COMPANY_CHAT_UNLINKED)->count());
    }

    public function test_same_group_moves_to_new_company(): void
    {
        $old = Company::factory()->create(['telegram_chat_id' => -100123, 'telegram_chat_title' => 'Sales team']);
        $new = Company::factory()->create();
        $owner = User::factory()->owner()->create();
        $this->link($owner, 777);
        $code = $this->codeFrom(Linking::companyLinkUrl($owner, $new));

        [$chat, $from] = $this->group(-100123, 777);
        $this->assertTrue(Linking::consume($code, $chat, $from)->is(LinkResult::COMPANY_LINKED));

        $this->assertNull($old->refresh()->telegram_chat_id);
        $this->assertSame(-100123, $new->refresh()->telegram_chat_id);
    }

    public function test_migrate_chat_updates_company(): void
    {
        $company = Company::factory()->create(['telegram_chat_id' => -4001, 'telegram_chat_title' => 'Sales team']);
        $untouched = Company::factory()->create(['telegram_chat_id' => -4002]);

        Linking::migrateChat(-4001, -1001234567890);

        $this->assertSame(-1001234567890, $company->refresh()->telegram_chat_id);
        $this->assertSame('Sales team', $company->telegram_chat_title);
        $this->assertSame(-4002, $untouched->refresh()->telegram_chat_id);
    }

    public function test_migrate_chat_repoints_pending_company_rows(): void
    {
        $company = Company::factory()->create(['telegram_chat_id' => -4001]);
        [$a1, $a2, $a3] = array_map(fn () => (int) DB::table('activity_log')->insertGetId(['log_name' => 'crm', 'description' => 'x', 'event' => 'deal.opened', 'created_at' => now(), 'updated_at' => now()]), [1, 2, 3]);
        $pending = TelegramMessage::query()->create(['kind' => 'company', 'company_id' => $company->id, 'chat_id' => -4001, 'activity_id' => $a1]);
        $dup = TelegramMessage::query()->create(['kind' => 'company', 'company_id' => $company->id, 'chat_id' => -4001, 'activity_id' => $a2]);
        TelegramMessage::query()->create(['kind' => 'company', 'company_id' => $company->id, 'chat_id' => -1001234567890, 'activity_id' => $a2, 'status' => 'sent']);
        $sent = TelegramMessage::query()->create(['kind' => 'company', 'company_id' => $company->id, 'chat_id' => -4001, 'activity_id' => $a3, 'status' => 'sent']);

        Linking::migrateChat(-4001, -1001234567890);

        $this->assertSame(-1001234567890, $pending->refresh()->chat_id);
        $this->assertSame('pending', $pending->status);
        $this->assertSame('skipped', $dup->refresh()->status);
        $this->assertSame(-4001, $sent->refresh()->chat_id);
    }

    public function test_code_check_constraint_requires_exactly_one_target(): void
    {
        $user = User::factory()->owner()->create();
        $this->expectException(QueryException::class);

        TelegramLinkCode::query()->create([
            'code_hash' => str_repeat('a', 64),
            'created_by' => $user->id,
            'expires_at' => now()->addMinute(),
        ]);
    }

    public function test_unlink_user_is_atomic(): void
    {
        $user = User::factory()->teamLead()->create();
        $this->link($user, 101);
        $code = $this->codeFrom(Linking::userLinkUrl($user));

        // Сбой после обновления человека: журнал падает.
        Activity::creating(function (): never {
            throw new \RuntimeException('journal down');
        });

        try {
            Linking::unlinkUser($user, 'chat_gone');
            $this->fail('Expected the journal failure to surface.');
        } catch (\RuntimeException $e) {
            $this->assertSame('journal down', $e->getMessage());
        }

        $this->assertSame(101, $user->refresh()->telegram_chat_id);
        $this->assertNull(TelegramLinkCode::query()->where('code_hash', hash('sha256', $code))->sole()->used_at);
        $this->assertTrue(TelegramLinkCode::query()->where('code_hash', hash('sha256', $code))->sole()->expires_at->isFuture());
        $this->assertSame(0, $user->notifications()->count());
    }
}
