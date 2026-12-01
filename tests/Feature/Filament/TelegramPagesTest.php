<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\MyTelegram;
use App\Filament\Resources\Companies\Pages\ViewCompany;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Widgets\TelegramLinkBanner;
use App\Jobs\DeliverTelegramMessage;
use App\Models\Company;
use App\Models\TelegramLinkCode;
use App\Models\TelegramMessage;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use PHPUnit\Framework\ExpectationFailedException;
use Tests\TestCase;

class TelegramPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['telegram.token' => 'test-token', 'telegram.username' => 'gshome_test_bot']);
    }

    private function linked(User $user): User
    {
        $user->forceFill(['telegram_chat_id' => 777000 + $user->id, 'telegram_username' => 'nino', 'telegram_linked_at' => now()])->save();

        return $user;
    }

    public function test_user_gets_link_on_my_telegram(): void
    {
        $agent = User::factory()->agent(User::factory()->teamLead()->create())->create();
        $this->actingAs($agent);

        $component = Livewire::test(MyTelegram::class)->assertSee(__('gshome.telegram.my.not_linked'))->call('link');

        $url = $component->get('linkUrl');
        $this->assertStringStartsWith('https://t.me/gshome_test_bot?start=', $url);
        $component->assertSee($url);
        $this->assertSame(1, TelegramLinkCode::query()->where('user_id', $agent->id)->count());
    }

    public function test_user_unlinks_own_telegram(): void
    {
        $agent = $this->linked(User::factory()->agent(User::factory()->teamLead()->create())->create());
        $this->actingAs($agent);

        Livewire::test(MyTelegram::class)->assertSee('nino')->call('unlink')->assertSee(__('gshome.telegram.my.not_linked'));

        $this->assertNull($agent->fresh()->telegram_chat_id);
    }

    public function test_agent_cannot_run_company_link_action(): void
    {
        $company = Company::factory()->create();
        $this->actingAs(User::factory()->owner()->create());
        $component = Livewire::test(ViewCompany::class, ['record' => $company->getRouteKey()]);

        // Тот же компонент, но запрос делает уже агент: кнопки нет, а действие на сервере отказывает.
        $agent = User::factory()->agent(User::factory()->teamLead($company)->create())->create();
        $this->actingAs($agent);

        $refused = false;
        try {
            $component->callAction('linkChat', ['telegram_locale' => 'ru']);
        } catch (ExpectationFailedException) {
            $refused = true; // Действие скрыто и не вызывается — ровно это и проверяем.
        }
        $this->assertTrue($refused);

        $this->assertSame(0, TelegramLinkCode::query()->count());
        $this->assertSame('ka', $company->fresh()->telegram_locale);
    }

    public function test_company_owner_links_own_company_chat(): void
    {
        $company = Company::factory()->create();
        $this->actingAs(User::factory()->companyOwner($company)->create());

        Livewire::test(ViewCompany::class, ['record' => $company->getRouteKey()])
            ->callAction('linkChat', ['telegram_locale' => 'ru'])
            ->assertNotified(__('gshome.telegram.company.link_ready'));

        $this->assertSame('ru', $company->fresh()->telegram_locale);
        $this->assertSame(1, TelegramLinkCode::query()->where('company_id', $company->id)->count());
    }

    public function test_agent_cannot_unlink_other(): void
    {
        $company = Company::factory()->create();
        $lead = User::factory()->teamLead($company)->create();
        $agent = User::factory()->agent($lead)->create();
        $other = $this->linked(User::factory()->agent($lead)->create());
        $this->actingAs(User::factory()->companyOwner($company)->create());

        Livewire::test(ListUsers::class)
            ->assertActionHidden(TestAction::make('unlinkTelegram')->table($other));

        $this->assertNotNull($other->fresh()->telegram_chat_id);
        $this->assertNull($agent->fresh()->telegram_chat_id);
    }

    public function test_owner_unlinks_other(): void
    {
        $other = $this->linked(User::factory()->agent(User::factory()->teamLead()->create())->create());
        $this->actingAs(User::factory()->owner()->create());

        Livewire::test(ListUsers::class)
            ->callAction(TestAction::make('unlinkTelegram')->table($other))
            ->assertNotified(__('gshome.telegram.users.unlinked'));

        $this->assertNull($other->fresh()->telegram_chat_id);
    }

    public function test_company_owner_sends_test_message(): void
    {
        Queue::fake();
        $company = Company::factory()->create();
        $company->forceFill(['telegram_chat_id' => -100123, 'telegram_chat_title' => 'Team chat'])->save();
        $owner = User::factory()->companyOwner($company)->create();
        $this->actingAs($owner);

        Livewire::test(ViewCompany::class, ['record' => $company->getRouteKey()])
            ->assertSee('Team chat')
            ->callAction('testChat')
            ->assertNotified(__('gshome.telegram.company.test_sent'));

        $row = TelegramMessage::query()->where('company_id', $company->id)->firstOrFail();
        $this->assertSame(TelegramMessage::KIND_TEST, $row->kind);
        $this->assertSame(-100123, $row->chat_id);
        Queue::assertPushed(DeliverTelegramMessage::class, fn (DeliverTelegramMessage $job) => $job->rowId === $row->id);
    }

    public function test_company_owner_unlinks_chat(): void
    {
        $company = Company::factory()->create();
        $company->forceFill(['telegram_chat_id' => -100123, 'telegram_chat_title' => 'Team chat'])->save();
        $this->actingAs(User::factory()->companyOwner($company)->create());

        Livewire::test(ViewCompany::class, ['record' => $company->getRouteKey()])->callAction('unlinkChat');

        $this->assertNull($company->fresh()->telegram_chat_id);
    }

    public function test_banner_shown_for_unlinked_and_hidden_when_linked_or_bot_off(): void
    {
        $agent = User::factory()->agent(User::factory()->teamLead()->create())->create();
        $this->actingAs($agent);

        Livewire::test(TelegramLinkBanner::class)->assertSee(__('gshome.telegram.banner.text'));

        config(['telegram.token' => null]);
        Livewire::test(TelegramLinkBanner::class)->assertDontSee(__('gshome.telegram.banner.text'));

        config(['telegram.token' => 'test-token']);
        $this->actingAs($this->linked($agent));
        Livewire::test(TelegramLinkBanner::class)->assertDontSee(__('gshome.telegram.banner.text'));
    }

    public function test_banner_hidden_when_linked(): void
    {
        $this->actingAs($this->linked(User::factory()->agent(User::factory()->teamLead()->create())->create()));

        Livewire::test(TelegramLinkBanner::class)->assertDontSee(__('gshome.telegram.banner.text'));
    }
}
