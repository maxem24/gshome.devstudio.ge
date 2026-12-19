<?php

namespace Tests\Feature\Portals;

use App\Crm\Exceptions\CrmForbidden;
use App\Jobs\SyncCollectorCredentials;
use App\Models\PortalAccount;
use App\Models\User;
use App\Portals\CollectorBindings;
use App\Portals\Portal;
use App\Portals\PortalAccounts;
use App\RealEstate\Collector\CollectorApiException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\RealEstateFake;
use Tests\TestCase;

class CollectorBindingsTest extends TestCase
{
    use RefreshDatabase;

    private User $agent;

    protected function setUp(): void
    {
        parent::setUp();
        RealEstateFake::configure();
        Cache::flush();
        $this->agent = User::factory()->agent(User::factory()->teamLead()->create())->create(['name' => 'Ana']);
    }

    private static function bound(string $name): array
    {
        return ['bound' => true, 'collector' => ['name' => $name, 'online' => true, 'version' => '1.3.0', 'portals_ready' => true]];
    }

    /** @return list<array<mixed>> */
    private function puts(): array
    {
        return Http::recorded(fn (Request $r) => $r->method() === 'PUT')->map(fn ($p) => $p[0]->data())->values()->all();
    }

    public function test_reconcile_pushes_after_bound_turns_true_and_on_new_collector_name(): void
    {
        $ss = PortalAccount::factory()->for($this->agent)->portal(Portal::SsGe)->create(['login' => 'a@ss.ge', 'password' => 'p1']);
        $mh = PortalAccount::factory()->for($this->agent)->portal(Portal::MyHome)->create(['login' => 'a@tnet.ge', 'password' => 'p2']);
        Http::fake([
            RealEstateFake::URL.'/collector-bindings/'.$this->agent->id => Http::sequence()
                ->push(['bound' => false])->push(self::bound('A'))->push(self::bound('A'))->push(self::bound('B')),
            RealEstateFake::URL.'/collector-bindings/*/credentials' => Http::response(null, 204),
        ]);
        $bindings = app(CollectorBindings::class);

        $this->assertFalse($bindings->reconcile($this->agent)->bound);
        $this->assertCount(0, $this->puts());

        $this->assertTrue($bindings->reconcile($this->agent)->bound);
        $this->assertEqualsCanonicalizing([
            ['portal' => 'ssge', 'login' => 'a@ss.ge', 'password' => 'p1', 'version' => $ss->collectorVersion()],
            ['portal' => 'myhome', 'login' => 'a@tnet.ge', 'password' => 'p2', 'version' => $mh->collectorVersion()],
        ], $this->puts());

        $bindings->reconcile($this->agent); // тот же сборщик — не досылаем
        $this->assertCount(2, $this->puts());

        $bindings->reconcile($this->agent); // другой мак — досылаем снова
        $this->assertCount(4, $this->puts());
    }

    public function test_save_account_queues_sync_and_job_puts_new_version(): void
    {
        Queue::fake();
        $accounts = new PortalAccounts;
        $accounts->save($this->agent, Portal::SsGe, 'a@ss.ge', 'p1', $this->agent);
        $account = $accounts->save($this->agent, Portal::SsGe, 'a@ss.ge', 'p2', $this->agent);

        Queue::assertPushed(SyncCollectorCredentials::class, 2);
        Http::fake([RealEstateFake::URL.'/collector-bindings/*' => Http::response(null, 204)]);
        (new SyncCollectorCredentials($this->agent->id, Portal::SsGe, $account->id))->handle(app(CollectorBindings::class));

        $this->assertSame([['portal' => 'ssge', 'login' => 'a@ss.ge', 'password' => 'p2', 'version' => $account->id * 1_000_000 + 2]], $this->puts());
    }

    public function test_myhome_account_is_pushed_with_portal_myhome(): void
    {
        $account = PortalAccount::factory()->for($this->agent)->portal(Portal::MyHome)->create(['login' => 'a@tnet.ge', 'password' => 'p']);
        Http::fake([RealEstateFake::URL.'/collector-bindings/*' => Http::response(null, 204)]);

        app(CollectorBindings::class)->pushAccount($account);

        $this->assertSame('myhome', $this->puts()[0]['portal']);
    }

    public function test_clear_account_sends_clear(): void
    {
        Queue::fake();
        $account = PortalAccount::factory()->for($this->agent)->portal(Portal::SsGe)->create();
        (new PortalAccounts)->clear($account, $this->agent);

        Queue::assertPushed(SyncCollectorCredentials::class, fn (SyncCollectorCredentials $job) => $job->accountId === null && $job->portal === Portal::SsGe);
        Http::fake([RealEstateFake::URL.'/collector-bindings/*' => Http::response(null, 204)]);
        (new SyncCollectorCredentials($this->agent->id, Portal::SsGe, null))->handle(app(CollectorBindings::class));

        $this->assertSame([['portal' => 'ssge', 'clear' => true]], $this->puts());
    }

    public function test_not_bound_push_is_quiet(): void
    {
        $account = PortalAccount::factory()->for($this->agent)->portal(Portal::SsGe)->create();
        Http::fake([RealEstateFake::URL.'/collector-bindings/*' => Http::response(['error' => ['code' => 'not_bound', 'message' => '']], 409)]);

        app(CollectorBindings::class)->pushAccount($account);

        $this->assertCount(1, $this->puts());
    }

    public function test_version_grows_after_clear_and_new_account(): void
    {
        Queue::fake();
        $accounts = new PortalAccounts;
        $old = $accounts->save($this->agent, Portal::SsGe, 'a@ss.ge', 'p', $this->agent);
        $old->credentials_version = 999;
        $old->save();
        $accounts->clear($old, $this->agent);
        $new = $accounts->save($this->agent, Portal::SsGe, 'a@ss.ge', 'p', $this->agent);

        $this->assertGreaterThan($old->collectorVersion(), $new->collectorVersion());
    }

    public function test_status_is_cached_and_unbind_sends_delete(): void
    {
        Http::fake([RealEstateFake::URL.'/collector-bindings/'.$this->agent->id => Http::sequence()->push(self::bound('A'))->push(null, 204)]);
        $bindings = app(CollectorBindings::class);

        $bindings->status($this->agent);
        $bindings->status($this->agent);
        $bindings->unbind($this->agent);

        $this->assertCount(1, Http::recorded(fn (Request $r) => $r->method() === 'GET'));
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE');
    }

    public function test_issue_code_only_for_people_with_a_team(): void
    {
        $owner = User::factory()->owner()->create();

        $this->expectException(CrmForbidden::class);
        app(CollectorBindings::class)->issueCode($owner);
    }

    public function test_late_clear_after_new_account_pushes_the_new_one(): void
    {
        Queue::fake();
        $accounts = new PortalAccounts;
        $old = $accounts->save($this->agent, Portal::SsGe, 'old@ss.ge', 'p1', $this->agent);
        $accounts->clear($old, $this->agent);
        $new = $accounts->save($this->agent, Portal::SsGe, 'new@ss.ge', 'p2', $this->agent);
        Http::fake([RealEstateFake::URL.'/collector-bindings/*' => Http::response(null, 204)]);

        // Очистка дошла до воркера позже новой учётки — не стирает её, а досылает.
        (new SyncCollectorCredentials($this->agent->id, Portal::SsGe, null))->handle(app(CollectorBindings::class));

        $this->assertSame([['portal' => 'ssge', 'login' => 'new@ss.ge', 'password' => 'p2', 'version' => $new->collectorVersion()]], $this->puts());
    }

    public function test_sync_jobs_of_one_agent_and_portal_do_not_overlap(): void
    {
        $a = (new SyncCollectorCredentials(5, Portal::SsGe, null))->middleware()[0];
        $b = (new SyncCollectorCredentials(5, Portal::SsGe, 9))->middleware()[0];

        $this->assertSame($a->key, $b->key);
        $this->assertNotSame($a->key, (new SyncCollectorCredentials(5, Portal::MyHome, null))->middleware()[0]->key);
    }

    public function test_failed_push_is_retried_on_next_reconcile(): void
    {
        PortalAccount::factory()->for($this->agent)->portal(Portal::SsGe)->create(['login' => 'a@ss.ge', 'password' => 'p1']);
        Http::fake([
            RealEstateFake::URL.'/collector-bindings/*/credentials' => Http::sequence()->push('', 503)->push(null, 204),
            RealEstateFake::URL.'/collector-bindings/'.$this->agent->id => Http::response(self::bound('A')),
        ]);
        $bindings = app(CollectorBindings::class);

        try {
            $bindings->reconcile($this->agent);
        } catch (CollectorApiException) {
        }
        $bindings->reconcile($this->agent);

        $this->assertCount(2, $this->puts());
    }

    public function test_unavailable_status_is_cached_briefly(): void
    {
        Http::fake([RealEstateFake::URL.'/collector-bindings/*' => Http::response('', 503)]);
        $bindings = app(CollectorBindings::class);

        foreach ([1, 2] as $_) {
            try {
                $bindings->status($this->agent);
                $this->fail('exception expected');
            } catch (CollectorApiException) {
            }
        }

        Http::assertSentCount(1);
    }

    /** Сменили APP_KEY: пароль не читается — копию не шлём и страница не падает (агент введёт пароль заново). */
    public function test_unreadable_password_is_not_pushed_and_does_not_throw(): void
    {
        $account = PortalAccount::factory()->for($this->agent)->portal(Portal::SsGe)->create();
        DB::table('portal_accounts')->where('id', $account->id)->update(['password' => 'not-encrypted']);
        Http::fake([RealEstateFake::URL.'/collector-bindings/*' => Http::response(null, 204)]);

        app(CollectorBindings::class)->pushAccount($account->fresh());

        $this->assertCount(0, $this->puts());
    }
}
