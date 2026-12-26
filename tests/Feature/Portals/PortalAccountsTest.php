<?php

namespace Tests\Feature\Portals;

use App\Crm\Exceptions\CrmForbidden;
use App\Crm\Journal;
use App\Enums\PhoneKind;
use App\Jobs\CheckPortalAccount;
use App\Models\Phone;
use App\Models\PortalAccount;
use App\Models\User;
use App\Portals\Portal;
use App\Portals\PortalAccounts;
use App\Portals\PortalAccountStatus;
use App\Portals\SsGe\CollectorSsGeGateway;
use App\Portals\SsGe\SsGeGateway;
use App\RealEstate\Collector\CollectorApi;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\NullQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\HttpSsGeGateway;
use Tests\Support\RealEstateFake;
use Tests\TestCase;

class PortalAccountsTest extends TestCase
{
    use RefreshDatabase;

    private const MYHOME_AUTH = 'accounts.tnet.ge/api/ka/user/auth';

    private const SSGE_API = 'api-gateway.ss.ge/v1/';

    private PortalAccounts $accounts;

    protected function setUp(): void
    {
        parent::setUp();
        HttpSsGeGateway::install(); // ss.ge без сборщика: логика клиента против подменённого api-gateway
        $this->accounts = new PortalAccounts;
        Cache::flush();
        RealEstateFake::seedPortalCodes(); // flush стёр таблицы кодов порталов
    }

    private function agent(): User
    {
        return User::factory()->agent(User::factory()->teamLead()->create())->create();
    }

    private function account(User $agent, Portal $portal, array $state = []): PortalAccount
    {
        return PortalAccount::factory()->for($agent)->portal($portal)->create($state + ['password' => 'pw-one']);
    }

    private function personalPhone(User $agent, string $number): void
    {
        Phone::factory()->heldBy($agent)->create(['number' => $number, 'kind' => PhoneKind::Personal]);
    }

    /** ss.ge: токен уже в кеше (вход проверен в SsGeClientTest), фейки — только профиль и список номеров. */
    private function fakeSsGe(mixed $phonesResponse, mixed $profile = null): void
    {
        Http::fake([
            self::SSGE_API.'Account/profile' => $profile ?? Http::response(['userId' => 'u-1']),
            self::SSGE_API.'Account/user-approved-phone-number-list-with-phone-check*' => $phonesResponse,
        ]);
    }

    private function seedSsGeToken(PortalAccount $account): void
    {
        Cache::put(sprintf('portals:ssge:token:%d:%d', $account->id, $account->credentials_version), 'FAKE.TOKEN', 300);
    }

    private function fakeMyHomeOk(): void
    {
        Http::fake([
            self::MYHOME_AUTH => Http::response(['data' => ['access_token' => 'FAKE.TOKEN']]),
            'api-statements.tnet.ge/v1/locations/cities' => Http::response(['data' => []]),
        ]);
    }

    // --- save ---

    public function test_save_by_someone_else_is_forbidden(): void
    {
        Queue::fake();
        $agent = $this->agent();

        $this->expectException(CrmForbidden::class);
        $this->accounts->save($agent, Portal::MyHome, 'a@example.test', 'pw', User::factory()->owner()->create());
    }

    public function test_save_creates_account_as_checking_and_dispatches_check_without_password_in_journal(): void
    {
        Queue::fake();
        $agent = $this->agent();

        $account = $this->accounts->save($agent, Portal::MyHome, ' a@example.test ', 'secret-pw-1', $agent);

        $this->assertSame(PortalAccountStatus::Checking, $account->status);
        $this->assertSame('a@example.test', $account->login);
        $this->assertSame('secret-pw-1', $account->password);
        $this->assertSame(1, $account->credentials_version);
        Queue::assertPushedOn('portals', CheckPortalAccount::class, fn (CheckPortalAccount $job) => $job->accountId === $account->id && $job->connection === config('queue.portals_connection'));

        $activity = Activity::query()->where('event', Journal::PORTAL_ACCOUNT_SAVED)->firstOrFail();
        $this->assertSame('myhome', $activity->properties['portal']);
        $this->assertSame('a@example.test', $activity->properties['login']);
        $this->assertStringNotContainsString('secret-pw-1', $activity->properties->toJson());
    }

    public function test_password_never_reaches_the_stack_trace_of_a_failure_inside_save(): void
    {
        // В контейнерах zend.exception_ignore_args = 0: аргументы попадают в getTraceAsString() → laravel.log.
        // Строки там обрезаются до 15 символов, поэтому пароль короче — иначе тест прошёл бы впустую.
        $previous = ini_set('zend.exception_ignore_args', '0');
        Queue::fake();
        $agent = $this->agent();
        PortalAccount::saving(fn () => throw new RuntimeException('db down'));

        try {
            $this->accounts->save($agent, Portal::MyHome, 'a@example.test', 'Tr4ce-Pw-9', $agent);
            $this->fail('RuntimeException expected');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('PortalAccounts->save(', $e->getTraceAsString());
            $this->assertStringNotContainsString('Tr4ce-Pw-9', $e->getTraceAsString());
        } finally {
            ini_set('zend.exception_ignore_args', (string) $previous);
        }
    }

    // --- recheck ---

    public function test_recheck_sets_checking_and_dispatches_without_touching_credentials(): void
    {
        Queue::fake();
        $agent = $this->agent();
        $account = $this->account($agent, Portal::SsGe, ['status' => PortalAccountStatus::PhoneNotApproved, 'credentials_version' => 3]);

        $this->accounts->recheck($account, $agent);

        $account->refresh();
        $this->assertSame(PortalAccountStatus::Checking, $account->status);
        $this->assertSame(3, $account->credentials_version);
        $this->assertSame('pw-one', $account->password);
        Queue::assertPushedOn('portals', CheckPortalAccount::class, fn (CheckPortalAccount $job) => $job->accountId === $account->id && $job->connection === config('queue.portals_connection'));
    }

    public function test_recheck_by_someone_else_is_forbidden(): void
    {
        Queue::fake();
        $account = $this->account($this->agent(), Portal::SsGe, ['status' => PortalAccountStatus::AuthFailed]);

        try {
            $this->accounts->recheck($account, User::factory()->owner()->create());
            $this->fail('CrmForbidden expected');
        } catch (CrmForbidden) {
            $this->assertSame(PortalAccountStatus::AuthFailed, $account->refresh()->status);
            Queue::assertNothingPushed();
        }
    }

    public function test_new_account_requires_password(): void
    {
        Queue::fake();
        $agent = $this->agent();

        $this->expectException(\InvalidArgumentException::class);
        $this->accounts->save($agent, Portal::MyHome, 'a@example.test', '', $agent);
    }

    public function test_empty_password_keeps_old_one_and_version_when_login_same(): void
    {
        Queue::fake();
        $agent = $this->agent();
        $existing = $this->account($agent, Portal::MyHome, ['login' => 'a@example.test', 'status' => PortalAccountStatus::Ok]);

        $saved = $this->accounts->save($agent, Portal::MyHome, 'a@example.test', null, $agent);

        $this->assertTrue($saved->is($existing));
        $this->assertSame('pw-one', $saved->fresh()->password);
        $this->assertSame(1, $saved->fresh()->credentials_version);
        $this->assertSame(PortalAccountStatus::Checking, $saved->fresh()->status);
        $this->assertSame(1, PortalAccount::query()->where('user_id', $agent->id)->count());
        Queue::assertPushed(CheckPortalAccount::class);
    }

    public function test_new_password_or_new_login_bumps_version(): void
    {
        Queue::fake();
        $agent = $this->agent();
        $this->account($agent, Portal::MyHome, ['login' => 'a@example.test']);

        $byPassword = $this->accounts->save($agent, Portal::MyHome, 'a@example.test', 'pw-two', $agent);
        $this->assertSame(2, $byPassword->fresh()->credentials_version);
        $this->assertSame('pw-two', $byPassword->fresh()->password);

        $byLogin = $this->accounts->save($agent, Portal::MyHome, 'b@example.test', '', $agent);
        $this->assertSame(3, $byLogin->fresh()->credentials_version);
        $this->assertSame('pw-two', $byLogin->fresh()->password);
        $this->assertSame('b@example.test', $byLogin->fresh()->login);
    }

    // --- check ---

    public function test_check_ok_on_myhome_leaves_phone_approved_null(): void
    {
        $this->fakeMyHomeOk();
        $account = $this->account($this->agent(), Portal::MyHome, ['status' => PortalAccountStatus::Checking]);

        $checked = $this->accounts->check($account);

        $this->assertSame(PortalAccountStatus::Ok, $checked->status);
        $this->assertNotNull($checked->checked_at);
        $this->assertNull($checked->phone_approved);
    }

    public function test_check_auth_failed(): void
    {
        Http::fake([self::MYHOME_AUTH => Http::response(['message' => 'bad'], 401)]);
        $account = $this->account($this->agent(), Portal::MyHome, ['status' => PortalAccountStatus::Checking]);

        $checked = $this->accounts->check($account);

        $this->assertSame(PortalAccountStatus::AuthFailed, $checked->status);
        $this->assertNotNull($checked->checked_at);
    }

    public function test_check_unavailable_on_portal_outage(): void
    {
        Http::fake([self::MYHOME_AUTH => fn () => throw new ConnectionException('down')]);
        $account = $this->account($this->agent(), Portal::MyHome, ['status' => PortalAccountStatus::Checking]);

        $this->assertSame(PortalAccountStatus::Unavailable, $this->accounts->check($account)->status);
    }

    /** Review Focus 2: пароль под другим APP_KEY — auth_failed, не 500. */
    public function test_undecryptable_password_is_auth_failed(): void
    {
        $this->fakeMyHomeOk();
        $account = $this->account($this->agent(), Portal::MyHome, ['status' => PortalAccountStatus::Checking]);
        $foreign = (new Encrypter(str_repeat('k', 32), 'aes-256-cbc'))->encryptString('foreign');
        DB::table('portal_accounts')->where('id', $account->id)->update(['password' => $foreign]);

        $checked = $this->accounts->check($account->fresh());

        $this->assertSame(PortalAccountStatus::AuthFailed, $checked->status);
        Http::assertNothingSent();
    }

    public function test_unexpected_error_marks_unavailable_and_is_rethrown(): void
    {
        Http::fake([self::MYHOME_AUTH => fn () => throw new RuntimeException('bug')]);
        $account = $this->account($this->agent(), Portal::MyHome, ['status' => PortalAccountStatus::Checking]);

        try {
            $this->accounts->check($account);
            $this->fail('RuntimeException expected');
        } catch (RuntimeException) {
            $this->assertSame(PortalAccountStatus::Unavailable, $account->fresh()->status);
        }
    }

    public function test_ssge_agent_phone_among_approved_is_ok_and_approved(): void
    {
        $agent = $this->agent();
        $this->personalPhone($agent, '+995555123456');
        $account = $this->account($agent, Portal::SsGe, ['status' => PortalAccountStatus::Checking]);
        $this->seedSsGeToken($account);
        $this->fakeSsGe(Http::response([['phoneNumber' => '555123456']]));

        $checked = $this->accounts->check($account);

        $this->assertSame(PortalAccountStatus::Ok, $checked->status);
        $this->assertTrue($checked->phone_approved);
    }

    public function test_ssge_agent_phone_not_among_approved(): void
    {
        $agent = $this->agent();
        $this->personalPhone($agent, '+995555999888');
        $account = $this->account($agent, Portal::SsGe, ['status' => PortalAccountStatus::Checking]);
        $this->seedSsGeToken($account);
        $this->fakeSsGe(Http::response([['phoneNumber' => '555123456']]));

        $checked = $this->accounts->check($account);

        $this->assertSame(PortalAccountStatus::PhoneNotApproved, $checked->status);
        $this->assertFalse($checked->phone_approved);
    }

    public function test_ssge_unparseable_list_is_ok_with_null(): void
    {
        $agent = $this->agent();
        $this->personalPhone($agent, '+995555123456');
        $account = $this->account($agent, Portal::SsGe, ['status' => PortalAccountStatus::Checking]);
        $this->seedSsGeToken($account);
        $this->fakeSsGe(Http::response('<html>oops</html>', 200));

        $checked = $this->accounts->check($account);

        $this->assertSame(PortalAccountStatus::Ok, $checked->status);
        $this->assertNull($checked->phone_approved);
    }

    /** Review Focus 5. */
    public function test_ssge_agent_without_personal_phone_is_phone_not_approved(): void
    {
        $agent = $this->agent();
        Phone::factory()->heldBy($agent)->office()->create(['number' => '+995555123456']);
        $account = $this->account($agent, Portal::SsGe, ['status' => PortalAccountStatus::Checking]);
        $this->seedSsGeToken($account);
        $this->fakeSsGe(Http::response([['phoneNumber' => '555123456']]));

        $checked = $this->accounts->check($account);

        $this->assertSame(PortalAccountStatus::PhoneNotApproved, $checked->status);
        $this->assertFalse($checked->phone_approved);
    }

    public function test_agent_phone_is_first_personal_by_id_in_nine_digits(): void
    {
        $agent = $this->agent();
        $this->assertNull($this->accounts->agentPhone($agent));

        Phone::factory()->heldBy($agent)->office()->create(['number' => '+995555000000']);
        $this->personalPhone($agent, '+995555111222');
        $this->personalPhone($agent, '+995555333444');

        $this->assertSame('555111222', $this->accounts->agentPhone($agent));
    }

    // --- current / clear ---

    public function test_current_returns_live_account_only(): void
    {
        $agent = $this->agent();
        $this->assertNull($this->accounts->current($agent, Portal::MyHome));

        $account = $this->account($agent, Portal::MyHome);
        $this->assertTrue($account->is($this->accounts->current($agent, Portal::MyHome)));
        $this->assertNull($this->accounts->current($agent, Portal::SsGe));

        $account->delete();
        $this->assertNull($this->accounts->current($agent, Portal::MyHome));
    }

    public function test_clear_by_agent_and_by_owner_soft_deletes_and_journals(): void
    {
        $agent = $this->agent();
        $mine = $this->account($agent, Portal::MyHome);
        $this->accounts->clear($mine, $agent);
        $this->assertSoftDeleted($mine);

        $other = $this->account($agent, Portal::SsGe);
        $this->accounts->clear($other, User::factory()->owner()->create());
        $this->assertSoftDeleted($other);

        $this->assertSame(2, Activity::query()->where('event', Journal::PORTAL_ACCOUNT_CLEARED)->count());
    }

    public function test_clear_wipes_password_and_forgets_cached_token_and_lock(): void
    {
        $agent = $this->agent();
        foreach (Portal::cases() as $portal) {
            $account = $this->account($agent, $portal, ['credentials_version' => 4]);
            $key = sprintf('portals:%s:token:%d:4', $portal->value, $account->id);
            Cache::put($key, 'FAKE.TOKEN', 300);
            $this->assertTrue(Cache::lock($key.':lock', 60)->get());

            $this->accounts->clear($account, $agent);

            $trashed = PortalAccount::withTrashed()->findOrFail($account->id);
            $this->assertTrue($trashed->trashed());
            $this->assertSame('', $trashed->password);
            $this->assertNotSame('', $trashed->login, 'логин остаётся для истории');
            $this->assertFalse(Cache::has($key));
            $this->assertTrue(Cache::lock($key.':lock', 60)->get(), 'замок входа снят');
        }
    }

    public function test_clear_by_team_lead_is_forbidden(): void
    {
        $lead = User::factory()->teamLead()->create();
        $agent = User::factory()->agent($lead)->create();
        $account = $this->account($agent, Portal::MyHome);

        try {
            $this->accounts->clear($account, $lead);
            $this->fail('CrmForbidden expected');
        } catch (CrmForbidden) {
            $this->assertNotSoftDeleted($account);
        }
    }

    // --- джоба ---

    public function test_job_checks_account_and_ignores_missing_or_trashed(): void
    {
        $this->fakeMyHomeOk();
        $account = $this->account($this->agent(), Portal::MyHome, ['status' => PortalAccountStatus::Checking]);

        (new CheckPortalAccount($account->id))->handle($this->accounts);
        $this->assertSame(PortalAccountStatus::Ok, $account->fresh()->status);

        $account->delete();
        (new CheckPortalAccount($account->id))->handle($this->accounts);
        (new CheckPortalAccount(999999))->handle($this->accounts);
        $this->assertSame(PortalAccountStatus::Ok, PortalAccount::withTrashed()->findOrFail($account->id)->status);
    }

    public function test_failed_job_unsticks_checking_account_only(): void
    {
        $stuck = $this->account($this->agent(), Portal::MyHome, ['status' => PortalAccountStatus::Checking]);
        $done = $this->account($this->agent(), Portal::MyHome, ['status' => PortalAccountStatus::Ok]);

        (new CheckPortalAccount($stuck->id))->failed(new RuntimeException('killed'));
        (new CheckPortalAccount($done->id))->failed(new RuntimeException('killed'));
        (new CheckPortalAccount(999999))->failed(new RuntimeException('killed'));

        $this->assertSame(PortalAccountStatus::Unavailable, $stuck->fresh()->status);
        $this->assertNotNull($stuck->fresh()->checked_at);
        $this->assertSame(PortalAccountStatus::Ok, $done->fresh()->status);
    }

    /** timeout джобы < timeout supervisor < retry_after: иначе воркер убьют или джобу перевыдадут посреди проверки. */
    public function test_queue_timeouts_are_ordered(): void
    {
        $job = (new CheckPortalAccount(1))->timeout;
        $supervisor = config('horizon.defaults.supervisor-portals.timeout');
        $retryAfter = config('queue.connections.redis-portals.retry_after');

        $this->assertLessThan($supervisor, $job);
        $this->assertLessThan($retryAfter, $supervisor);
        $this->assertSame('redis-portals', config('horizon.defaults.supervisor-portals.connection'));
        $this->assertSame(90, config('queue.connections.redis.retry_after'));
    }

    /**
     * Джоба берёт подключение из config('queue.portals_connection'): в работе это redis-portals (Horizon),
     * в тестах phpunit.xml ставит portals-discard — драйвер null, джобу выбрасывает. Не sync: тот выполнил бы
     * проверку тут же и пошёл бы на портал; не redis-portals: тест без Queue::fake положил бы джобу
     * в рабочий Redis, и Horizon разработчика проверил бы настоящий портал.
     */
    public function test_check_queue_in_tests_discards_jobs_without_running_them(): void
    {
        $name = config('queue.portals_connection');
        $this->assertIsString($name);
        $this->assertNotSame('redis-portals', $name);
        $this->assertInstanceOf(NullQueue::class, Queue::connection($name));
        $this->assertSame($name, (new CheckPortalAccount(1))->connection);

        Http::fake();
        Http::preventStrayRequests();
        $agent = $this->agent();
        $account = $this->accounts->save($agent, Portal::SsGe, 'a@example.test', 'pw', $agent);

        Http::assertNothingSent();
        $this->assertSame(PortalAccountStatus::Checking, $account->refresh()->status);
    }

    /** Проверка ss.ge через настоящий шлюз сборщика (Real Estate подменён). */
    private function collectorCheck(array $rows): PortalAccount
    {
        RealEstateFake::configure();
        $this->app->bind(SsGeGateway::class, fn ($app, array $p) => new CollectorSsGeGateway(
            $app->make(CollectorApi::class), $p['account'], $p['keyPrefix'],
        ));
        $sequence = Http::sequence();
        foreach ($rows as [$body, $status]) {
            $sequence->push($body, $status);
        }
        Http::fake([RealEstateFake::URL.'/portal-requests' => $sequence, RealEstateFake::URL.'/collector-bindings/*' => Http::response(null, 204)]);
        $agent = $this->agent();
        $this->personalPhone($agent, '+995555123456');

        return $this->accounts->check($this->account($agent, Portal::SsGe, ['status' => PortalAccountStatus::Checking]));
    }

    private static function row(string $status, ?array $result = null, ?string $code = null): array
    {
        return [array_filter(['id' => 'u', 'status' => $status, 'deadline_at' => now()->addMinute()->toIso8601String(), 'result' => $result, 'error_code' => $code], fn ($v) => $v !== null), 200];
    }

    public function test_ssge_check_not_bound_sets_not_bound(): void
    {
        $this->assertSame(PortalAccountStatus::NotBound, $this->collectorCheck([[['error' => ['code' => 'not_bound', 'message' => '']], 409]])->status);
    }

    public function test_ssge_check_collector_offline_sets_collector_offline(): void
    {
        $this->assertSame(PortalAccountStatus::CollectorOffline, $this->collectorCheck([self::row('expired', null, 'collector_offline')])->status);
    }

    public function test_ssge_check_old_collector_sets_collector_offline(): void
    {
        $this->assertSame(PortalAccountStatus::CollectorOffline, $this->collectorCheck([[['error' => ['code' => 'collector_too_old', 'message' => '']], 409]])->status);
    }

    public function test_ssge_check_needs_human_sets_needs_human(): void
    {
        $this->assertSame(PortalAccountStatus::NeedsHuman, $this->collectorCheck([self::row('failed', null, 'needs_human')])->status);
    }

    public function test_ssge_check_login_limit_sets_login_limit(): void
    {
        $this->assertSame(PortalAccountStatus::LoginLimit, $this->collectorCheck([self::row('failed', null, 'login_limit')])->status);
    }

    public function test_ssge_check_auth_failed_via_collector(): void
    {
        $this->assertSame(PortalAccountStatus::AuthFailed, $this->collectorCheck([self::row('failed', null, 'auth_failed')])->status);
    }

    public function test_ssge_check_ok_and_phone_approved_via_collector(): void
    {
        $checked = $this->collectorCheck([
            self::row('done', ['ok' => true, 'login' => 'x', 'profile_id' => 'u-1']),
            self::row('done', ['http_status' => 200, 'json' => ['userApprovedPhoneNumbers' => [['userApprovedPhoneNumberId' => 7, 'phoneNumber' => '555123456']]]]),
        ]);

        $this->assertSame(PortalAccountStatus::Ok, $checked->status);
        $this->assertTrue($checked->phone_approved);
    }

    public function test_new_statuses_do_not_block_publishing(): void
    {
        foreach ([PortalAccountStatus::NotBound, PortalAccountStatus::CollectorOffline, PortalAccountStatus::NeedsHuman, PortalAccountStatus::LoginLimit] as $status) {
            $this->assertFalse($status->blocksPublishing(), $status->value);
        }
    }
}
