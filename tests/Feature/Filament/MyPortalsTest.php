<?php

namespace Tests\Feature\Filament;

use App\Enums\PhoneKind;
use App\Filament\Pages\MyPortals;
use App\Jobs\CheckPortalAccount;
use App\Models\Phone;
use App\Models\PortalAccount;
use App\Models\User;
use App\Portals\Portal;
use App\Portals\PortalAccountStatus;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\RealEstateFake;
use Tests\TestCase;

class MyPortalsTest extends TestCase
{
    use RefreshDatabase;

    private User $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agent = User::factory()->agent(User::factory()->teamLead()->create())->create();
        $this->actingAs($this->agent);
        RealEstateFake::configure();
        Http::fake([
            RealEstateFake::URL.'/collector-bindings/codes' => fn () => ($this->codeResponse)(),
            RealEstateFake::URL.'/collector-bindings/'.$this->agent->id.'/credentials' => Http::response(null, 204),
            RealEstateFake::URL.'/collector-bindings/'.$this->agent->id => fn (Request $r) => $r->method() === 'DELETE' ? Http::response(null, 204) : ($this->bindingResponse)(),
        ]);
        $this->fakeBinding(['bound' => false]);
    }

    /** @var Closure(): mixed */
    private Closure $bindingResponse;

    /** @var Closure(): mixed */
    private Closure $codeResponse;

    /** Связка программы агента на сайте Real Estate: статус и ответ на выдачу кода. */
    private function fakeBinding(array|Closure $status, ?Closure $code = null): void
    {
        $this->bindingResponse = $status instanceof Closure ? $status : fn () => Http::response($status);
        $this->codeResponse = $code ?? fn () => Http::response(['code' => 'K7Q2M9', 'expires_at' => '2026-12-18T12:10:00+00:00'], 201);
    }

    public function test_agent_saves_account_and_check_is_queued(): void
    {
        Queue::fake();

        Livewire::test(MyPortals::class)
            ->set('logins.myhome', 'nino@example.ge')
            ->set('passwords.myhome', 's3cret-pass')
            ->call('save', 'myhome')
            ->assertHasNoErrors()
            ->assertNotified(__('gshome.portals.my.saved'))
            ->assertDontSee('s3cret-pass')
            ->assertSet('passwords.myhome', '');

        $account = PortalAccount::query()->where('user_id', $this->agent->id)->firstOrFail();
        $this->assertSame(Portal::MyHome, $account->portal);
        $this->assertSame('nino@example.ge', $account->login);
        $this->assertSame('s3cret-pass', $account->password);
        $this->assertSame(PortalAccountStatus::Checking, $account->status);
        Queue::assertPushedOn('portals', CheckPortalAccount::class, fn (CheckPortalAccount $job) => $job->accountId === $account->id && $job->connection === config('queue.portals_connection'));
    }

    public function test_new_account_without_password_is_a_validation_error(): void
    {
        Queue::fake();

        Livewire::test(MyPortals::class)
            ->set('logins.myhome', 'nino@example.ge')
            ->call('save', 'myhome')
            ->assertHasErrors(['passwords.myhome']);

        $this->assertSame(0, PortalAccount::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_password_zero_is_a_password_not_empty(): void
    {
        Queue::fake();

        Livewire::test(MyPortals::class)
            ->set('logins.myhome', 'nino@example.ge')
            ->set('passwords.myhome', '0')
            ->call('save', 'myhome')
            ->assertHasNoErrors();

        $this->assertSame('0', PortalAccount::query()->where('user_id', $this->agent->id)->sole()->password);
    }

    public function test_typed_password_leaves_the_snapshot_after_a_validation_error(): void
    {
        Queue::fake();

        $page = Livewire::test(MyPortals::class)
            ->set('logins.myhome', '')
            ->set('passwords.myhome', 'Leak-Me-7')
            ->call('save', 'myhome')
            ->assertHasErrors(['logins.myhome'])
            ->assertSet('passwords.myhome', '')
            ->assertDontSee('Leak-Me-7');

        $this->assertStringNotContainsString('Leak-Me-7', (string) json_encode($page->snapshot));
        $this->assertSame(0, PortalAccount::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_empty_password_keeps_the_old_one_and_never_reaches_html(): void
    {
        Queue::fake();
        $account = PortalAccount::factory()->for($this->agent)->create(['login' => 'old@example.ge', 'password' => 's3cret-pass', 'status' => PortalAccountStatus::Ok]);

        Livewire::test(MyPortals::class)
            ->assertSet('logins.myhome', 'old@example.ge')
            ->assertSet('passwords.myhome', '')
            ->assertDontSee('s3cret-pass')
            ->set('logins.myhome', 'new@example.ge')
            ->call('save', 'myhome')
            ->assertHasNoErrors()
            ->assertDontSee('s3cret-pass');

        $account->refresh();
        $this->assertSame('new@example.ge', $account->login);
        $this->assertSame('s3cret-pass', $account->password);
        $this->assertSame(PortalAccountStatus::Checking, $account->status);
    }

    public function test_statuses_use_lang_texts(): void
    {
        PortalAccount::factory()->for($this->agent)->status(PortalAccountStatus::Ok)->create(['checked_at' => now()]);
        PortalAccount::factory()->for($this->agent)->portal(Portal::SsGe)->status(PortalAccountStatus::AuthFailed)->create();

        Livewire::test(MyPortals::class)
            ->assertSee(__('gshome.portals.account_status.ok'))
            ->assertSee(__('gshome.portals.account_status.auth_failed_reenter'));
    }

    public function test_phone_not_approved_shows_agents_own_number_or_hint(): void
    {
        PortalAccount::factory()->for($this->agent)->portal(Portal::SsGe)->status(PortalAccountStatus::PhoneNotApproved)->create();

        Livewire::test(MyPortals::class)
            ->assertSee(__('gshome.portals.account_status.phone_not_approved_no_phone'))
            ->assertSee(__('gshome.portals.account_status.no_phone_in_gshome'))
            ->assertDontSee(__('gshome.portals.account_status.phone_not_approved'))
            ->assertDontSee('+995');

        Phone::factory()->heldBy($this->agent)->create(['number' => '+995599123456', 'kind' => PhoneKind::Personal]);

        Livewire::test(MyPortals::class)
            ->assertSee('+995 599 12 34 56')
            ->assertSee(__('gshome.portals.account_status.phone_not_approved'))
            ->assertDontSee(__('gshome.portals.account_status.no_phone_in_gshome'))
            ->assertDontSee(__('gshome.portals.account_status.phone_not_approved_no_phone'));
    }

    public function test_recheck_queues_check_without_touching_credentials(): void
    {
        Queue::fake();
        $account = PortalAccount::factory()->for($this->agent)->portal(Portal::SsGe)->status(PortalAccountStatus::PhoneNotApproved)->create(['login' => 'a@example.ge']);
        $version = $account->credentials_version;

        Livewire::test(MyPortals::class)
            ->call('recheck', 'ssge')
            ->assertNotified(__('gshome.portals.my.rechecking'));

        $account->refresh();
        $this->assertSame(PortalAccountStatus::Checking, $account->status);
        $this->assertSame($version, $account->credentials_version);
        Queue::assertPushedOn('portals', CheckPortalAccount::class, fn (CheckPortalAccount $job) => $job->accountId === $account->id && $job->connection === config('queue.portals_connection'));
    }

    public function test_agent_clears_own_account(): void
    {
        $account = PortalAccount::factory()->for($this->agent)->create();

        Livewire::test(MyPortals::class)->call('clear', 'myhome')->assertNotified(__('gshome.portals.my.cleared'));

        $this->assertSoftDeleted($account);
    }

    public function test_polls_only_while_checking(): void
    {
        $account = PortalAccount::factory()->for($this->agent)->status(PortalAccountStatus::Ok)->create();

        Livewire::test(MyPortals::class)->assertDontSeeHtml('wire:poll');

        $account->forceFill(['status' => PortalAccountStatus::Checking])->save();

        Livewire::test(MyPortals::class)->assertSeeHtml('wire:poll.5s');
    }

    public function test_page_is_for_roles_that_publish(): void
    {
        $this->actingAs(User::factory()->teamLead()->create());
        $this->assertTrue(MyPortals::canAccess());

        $this->actingAs($this->agent);
        $this->assertTrue(MyPortals::canAccess());

        $this->actingAs(User::factory()->owner()->create());
        $this->assertFalse(MyPortals::canAccess());

        $this->actingAs(User::factory()->companyOwner()->create());
        $this->assertFalse(MyPortals::canAccess());
    }

    public function test_unknown_portal_is_rejected(): void
    {
        Livewire::test(MyPortals::class)->call('save', 'zillow')->assertStatus(404);
    }

    public function test_labels_exist_in_every_language(): void
    {
        foreach (['ru', 'en', 'ka'] as $locale) {
            app()->setLocale($locale);
            PortalAccount::query()->forceDelete();

            Livewire::test(MyPortals::class)
                ->assertSee(__('gshome.portals.my.title'), escape: false)
                ->assertSee(__('gshome.portals.my.save'))
                ->assertSee(__('gshome.portals.name.ssge'));
            $this->assertNotSame('gshome.portals.my.title', __('gshome.portals.my.title'));
        }
    }

    public function test_recheck_of_foreign_account_is_not_possible(): void
    {
        Queue::fake();
        $other = User::factory()->agent(User::factory()->teamLead()->create())->create();
        PortalAccount::factory()->for($other)->status(PortalAccountStatus::AuthFailed)->create();

        Livewire::test(MyPortals::class)->call('recheck', 'myhome');

        $this->assertSame(PortalAccountStatus::AuthFailed, PortalAccount::query()->where('user_id', $other->id)->firstOrFail()->status);
        Queue::assertNothingPushed();
    }

    public function test_issue_code_shows_code_and_expiry(): void
    {
        Livewire::test(MyPortals::class)
            ->call('issueCode')
            ->assertSee('K7Q2M9')
            ->assertSee(__('gshome.portals.collector.code_until', ['time' => '16:10']));
    }

    public function test_429_too_many_codes_shows_message(): void
    {
        $this->fakeBinding(['bound' => false], fn () => Http::response(['error' => ['code' => 'too_many_codes', 'message' => '']], 429));

        Livewire::test(MyPortals::class)
            ->call('issueCode')
            ->assertNotified(__('gshome.portals.collector.too_many_codes'));
    }

    public function test_bound_card_shows_name_and_online(): void
    {
        $this->fakeBinding(['bound' => true, 'collector' => ['name' => 'MacBook Nino', 'online' => true, 'version' => '1.3.0', 'portals_ready' => true]]);

        Livewire::test(MyPortals::class)
            ->assertSee('MacBook Nino')
            ->assertSee(__('gshome.portals.collector.online'))
            ->assertSee('1.3.0')
            ->assertDontSee(__('gshome.portals.collector.get_code'));
    }

    public function test_not_ready_shows_update_hint(): void
    {
        $this->fakeBinding(['bound' => true, 'collector' => ['name' => 'Mac', 'online' => true, 'version' => '1.2.0', 'portals_ready' => false]]);

        Livewire::test(MyPortals::class)->assertSee(__('gshome.portals.collector.update'));
    }

    public function test_unbind_calls_delete(): void
    {
        $this->fakeBinding(['bound' => true, 'collector' => ['name' => 'Mac', 'online' => true, 'version' => '1.3.0', 'portals_ready' => true]]);

        Livewire::test(MyPortals::class)->call('unbind');

        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/collector-bindings/'.$this->agent->id));
    }

    public function test_page_reconciles_and_pushes_credentials_after_new_binding(): void
    {
        PortalAccount::factory()->for($this->agent)->portal(Portal::SsGe)->create(['login' => 'a@ss.ge', 'password' => 'pw']);
        $this->fakeBinding(['bound' => true, 'collector' => ['name' => 'Mac', 'online' => true, 'version' => '1.3.0', 'portals_ready' => true]]);

        Livewire::test(MyPortals::class);

        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && $r['login'] === 'a@ss.ge');
    }

    public function test_site_unavailable_shows_card_without_crash(): void
    {
        $this->fakeBinding(fn () => Http::response('', 503));

        Livewire::test(MyPortals::class)->assertOk()->assertSee(__('gshome.portals.collector.site_unavailable'));
    }

    public function test_all_new_lang_keys_exist_in_ru_en_ka(): void
    {
        $keys = [
            'portals.collector.title', 'portals.collector.intro', 'portals.collector.get_code', 'portals.collector.code_until',
            'portals.collector.code_hint', 'portals.collector.online', 'portals.collector.offline', 'portals.collector.update',
            'portals.collector.unbind', 'portals.collector.unbind_confirm', 'portals.collector.unbound', 'portals.collector.too_many_codes',
            'portals.collector.site_unavailable', 'portals.collector.not_bound',
            'portals.errors.collector_api_unavailable', 'portals.errors.collector_login_mismatch', 'portals.errors.collector_lost',
            'portals.errors.collector_lost_create', 'portals.errors.collector_not_bound', 'portals.errors.collector_offline',
            'portals.errors.collector_too_old', 'portals.errors.collector_photo', 'portals.errors.ssge_challenge',
            'portals.errors.ssge_needs_human', 'portals.errors.ssge_login_limit', 'portals.action.ssge_no_drafts',
            'portals.account_status.not_bound', 'portals.account_status.collector_offline', 'portals.account_status.needs_human', 'portals.account_status.login_limit',
        ];
        foreach (['ru', 'en', 'ka'] as $locale) {
            foreach ($keys as $key) {
                $this->assertNotSame('gshome.'.$key, __('gshome.'.$key, [], $locale), "$locale: $key");
            }
        }
    }

    public function test_expired_code_is_hidden_and_polling_stops(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-18T12:00:00+00:00'));
        $page = Livewire::test(MyPortals::class)->call('issueCode')->assertSee('K7Q2M9')->assertSeeHtml('wire:poll.5s');

        $this->travel(11)->minutes();

        $page->call('$refresh')->assertDontSee('K7Q2M9')->assertDontSeeHtml('wire:poll.5s');
    }
}
