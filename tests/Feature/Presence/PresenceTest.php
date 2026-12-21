<?php

namespace Tests\Feature\Presence;

use App\Enums\Direction;
use App\Filament\Pages\ActivityPage;
use App\Models\Company;
use App\Models\PageVisit;
use App\Models\User;
use App\Models\UserSession;
use App\Presence\Presence;
use App\Presence\PresenceStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Активность сотрудников (решение 15.12.2026). */
class PresenceTest extends TestCase
{
    use RefreshDatabase;

    private User $lead;

    private User $nino;

    protected function setUp(): void
    {
        parent::setUp();
        $company = Company::factory()->create();
        $this->lead = User::factory()->teamLead($company, Direction::Rent)->create(['name' => 'Тимлид']);
        $this->nino = User::factory()->agent($this->lead)->create(['name' => 'Нино']);
    }

    public function test_beats_open_a_session_and_count_active_time_on_a_page(): void
    {
        $presence = app(Presence::class);
        $presence->beat($this->nino, 'a', '/admin/listings/13', 'Квартира в Ваке - JS Home', false);
        $this->travel(60)->seconds();
        $presence->beat($this->nino, 'a', '/admin/listings/13', 'Квартира в Ваке - JS Home', false);
        $this->travel(60)->seconds();
        $presence->beat($this->nino, 'a', '/admin/listings/13', 'Квартира в Ваке - JS Home', true);

        $visit = PageVisit::query()->sole();
        $this->assertSame('Объект №13 · Квартира в Ваке', $visit->label);
        $this->assertSame(60, $visit->active_seconds, 'неактивная минута не считается');
        $this->assertSame(1, UserSession::query()->count());
        $this->assertSame(PresenceStatus::Idle, $presence->now($this->nino)['status']);
    }

    public function test_new_page_is_a_new_visit_and_status_is_online(): void
    {
        $presence = app(Presence::class);
        $presence->beat($this->nino, 'a', '/admin/register', 'Реестр - JS Home', false);
        $presence->beat($this->nino, 'a', '/admin/my-objects', 'Мои объекты - JS Home', false);

        $this->assertSame(2, PageVisit::query()->count());
        $now = $presence->now($this->nino);
        $this->assertSame(PresenceStatus::Online, $now['status']);
        $this->assertSame('Мои объекты', $now['label']);
    }

    public function test_long_silence_closes_the_session_and_a_new_beat_opens_another(): void
    {
        $presence = app(Presence::class);
        $presence->beat($this->nino, 'a', '/admin', 'Обзор - JS Home', false);
        $this->travel(10)->minutes();
        $this->assertSame(PresenceStatus::Offline, $presence->now($this->nino)['status']);

        $presence->beat($this->nino, 'a', '/admin', 'Обзор - JS Home', false);

        $sessions = UserSession::query()->orderBy('id')->get();
        $this->assertCount(2, $sessions);
        $this->assertSame('timeout', $sessions[0]->end_reason);
        $this->assertNull($sessions[1]->ended_at);
    }

    public function test_logout_closes_and_sweep_drops_month_old_history(): void
    {
        $presence = app(Presence::class);
        $this->actingAs($this->nino);
        $presence->login($this->nino);
        $presence->logout($this->nino);
        $this->assertSame('logout', UserSession::query()->sole()->end_reason);

        UserSession::query()->create(['user_id' => $this->nino->id, 'started_at' => now()->subDays(31), 'last_seen_at' => now()->subDays(31)]);
        UserSession::query()->create(['user_id' => $this->nino->id, 'started_at' => now()->subMinutes(20), 'last_seen_at' => now()->subMinutes(10)]);

        [$closed, $deleted] = $presence->sweep();
        $this->assertSame(2, $closed, 'открытые без сигнала — и вчерашняя, и месячной давности');
        $this->assertSame(1, $deleted);
        $this->assertSame(2, UserSession::query()->count());
    }

    public function test_beat_endpoint_needs_login_and_foreign_urls_keep_only_the_path(): void
    {
        $this->postJson(route('presence.beat'), ['tab' => 'a', 'path' => '/admin', 'idle' => false])->assertUnauthorized();

        $this->actingAs($this->nino)
            ->postJson(route('presence.beat'), ['tab' => 'a', 'path' => 'https://evil.test/x?y=1', 'title' => 'X', 'idle' => false])
            ->assertNoContent();
        $this->assertSame('/x?y=1', PageVisit::query()->sole()->path);
    }

    public function test_lead_sees_the_team_page_and_the_agent_does_not(): void
    {
        app(Presence::class)->beat($this->nino, 'a', '/admin/register', 'Реестр - JS Home', false);

        $this->actingAs($this->lead);
        Livewire::test(ActivityPage::class)->assertOk()->assertSee('Нино')->assertSee('В сети')->assertSee('Реестр')
            // Нажатие на человека не уводит на его страницу.
            ->assertDontSeeHtml('target="_blank"')
            ->call('openDay', $this->nino->id)->assertSee(now('Asia/Tbilisi')->format('d.m.Y'));

        $this->actingAs($this->nino);
        $this->get(ActivityPage::getUrl())->assertForbidden();
    }

    public function test_evening_visits_belong_to_their_own_day(): void
    {
        $presence = app(Presence::class);
        $this->travelTo(now('Asia/Tbilisi')->startOfDay()->setTime(21, 30));
        $presence->beat($this->nino, 'a', '/admin/register', 'Реестр - JS Home', false);
        $this->travel(60)->seconds();
        $presence->beat($this->nino, 'a', '/admin/register', 'Реестр - JS Home', false);
        UserSession::query()->update(['ended_at' => now()]);

        $this->actingAs($this->lead);
        $page = Livewire::test(ActivityPage::class)->call('openDay', $this->nino->id);
        $view = function () use (&$page): array {
            $activity = $page->instance();
            $this->assertInstanceOf(ActivityPage::class, $activity);

            return $activity->dayView() ?? [];
        };
        $this->assertCount(1, $view()['sessions']);
        $this->assertSame(__('gshome.activity.m', ['m' => 1]), $view()['active']);

        // Назавтра вечерняя сессия остаётся во вчерашнем дне.
        $this->travel(1)->days();
        $page = Livewire::test(ActivityPage::class)->call('openDay', $this->nino->id);
        $this->assertSame([], $view()['sessions']);
        $this->assertSame(__('gshome.activity.m', ['m' => 0]), $view()['active']);
    }

    public function test_login_page_tells_about_activity_tracking(): void
    {
        $this->get('/admin/login')->assertOk()->assertSee('В системе ведётся учёт активности сотрудников.');
    }
}
