<?php

namespace Tests\Feature\Portals;

use App\Models\PortalAccount;
use App\Models\User;
use App\Portals\Exceptions\PortalAuthFailed;
use App\Portals\MyHome\MyHomeClient;
use App\Portals\PhotoFetcher;
use App\Portals\Portal;
use App\Portals\PortalClients;
use App\Portals\SsGe\SsGeClient;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\Support\RealEstateFake;
use Tests\TestCase;

class PortalClientsTest extends TestCase
{
    use RefreshDatabase;

    private const AUTH_URL = 'accounts.tnet.ge/api/ka/user/auth';

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PhotoFetcher::class, new PhotoFetcher(fn () => ['93.184.216.34']));
        Cache::flush();
        RealEstateFake::seedPortalCodes(); // flush стёр таблицы кодов порталов
    }

    private function account(Portal $portal, string $login = 'a@example.test', string $password = 'pw-one'): PortalAccount
    {
        return PortalAccount::factory()->for(User::factory())->portal($portal)->create(['login' => $login, 'password' => $password]);
    }

    private function fakeMyHome(): void
    {
        Http::fake([
            self::AUTH_URL => Http::response(['data' => ['access_token' => 'FAKE.TOKEN']]),
            'api-statements.tnet.ge/v1/locations/cities' => Http::response(['data' => []]),
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function authBodies(): array
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), self::AUTH_URL))
            ->map(fn (array $pair): array => $pair[0]->data())->values()->all();
    }

    public function test_for_builds_client_of_the_portal(): void
    {
        $this->assertInstanceOf(MyHomeClient::class, PortalClients::for(Portal::MyHome, $this->account(Portal::MyHome)));
        $this->assertInstanceOf(SsGeClient::class, PortalClients::for(Portal::SsGe, $this->account(Portal::SsGe)));
    }

    public function test_for_rejects_portal_mismatch(): void
    {
        $this->expectException(InvalidArgumentException::class);
        PortalClients::for(Portal::SsGe, $this->account(Portal::MyHome));
    }

    public function test_for_rejects_deleted_account(): void
    {
        $account = $this->account(Portal::MyHome);
        $account->delete();
        $this->expectException(InvalidArgumentException::class);
        PortalClients::for(Portal::MyHome, $account);
    }

    public function test_for_rejects_unsaved_account(): void
    {
        $this->expectException(InvalidArgumentException::class);
        PortalClients::for(Portal::MyHome, PortalAccount::factory()->for(User::factory())->portal(Portal::MyHome)->make());
    }

    /** Review Focus 3: токен первого агента не уходит во второй аккаунт. */
    public function test_two_accounts_log_in_with_their_own_login_and_tokens(): void
    {
        Http::fake([
            self::AUTH_URL => Http::sequence()
                ->push(['data' => ['access_token' => 'TOKEN.ONE']])
                ->push(['data' => ['access_token' => 'TOKEN.TWO']]),
            'api-statements.tnet.ge/v1/locations/cities' => Http::response(['data' => []]),
        ]);
        $one = $this->account(Portal::MyHome, 'one@example.test');
        $two = $this->account(Portal::MyHome, 'two@example.test');

        PortalClients::for(Portal::MyHome, $one)->verify();
        PortalClients::for(Portal::MyHome, $two)->verify();

        $logins = array_column($this->authBodies(), 'Email');
        $this->assertSame(['one@example.test', 'two@example.test'], $logins);
        $cities = Http::recorded(fn (Request $r) => str_contains($r->url(), 'locations/cities'))->values();
        $this->assertSame('TOKEN.ONE', $cities[0][0]->header('Global-Authorization')[0]);
        $this->assertSame('TOKEN.TWO', $cities[1][0]->header('Global-Authorization')[0]);
    }

    /** Review Focus 4: смена пароля при живом токене в кеше — следующий вход идёт новым паролем. */
    public function test_credentials_version_bump_forces_new_login_with_new_password(): void
    {
        $this->fakeMyHome();
        $account = $this->account(Portal::MyHome, 'a@example.test', 'pw-one');

        PortalClients::for(Portal::MyHome, $account)->verify();
        PortalClients::for(Portal::MyHome, $account)->verify();
        $this->assertCount(1, $this->authBodies(), 'токен из кеша');

        $account->update(['password' => 'pw-two', 'credentials_version' => $account->credentials_version + 1]);
        PortalClients::for(Portal::MyHome, $account)->verify();

        $bodies = $this->authBodies();
        $this->assertCount(2, $bodies);
        $this->assertSame('pw-two', $bodies[1]['Password']);
    }

    /** Review Focus 2: пароль под другим APP_KEY — PortalAuthFailed без секрета, не 500. */
    public function test_undecryptable_password_is_auth_failed_without_secret(): void
    {
        $this->fakeMyHome();
        $account = $this->account(Portal::MyHome);
        $foreign = (new Encrypter(str_repeat('k', 32), 'aes-256-cbc'))->encryptString('foreign-secret');
        DB::table('portal_accounts')->where('id', $account->id)->update(['password' => $foreign]);

        try {
            PortalClients::for(Portal::MyHome, $account->fresh())->verify();
            $this->fail('PortalAuthFailed expected');
        } catch (PortalAuthFailed $e) {
            $this->assertStringContainsString('заново', $e->getMessage());
            $this->assertStringNotContainsString('foreign-secret', $e->getMessage());
            $this->assertStringNotContainsString($foreign, $e->getMessage());
        }
        Http::assertNothingSent();
    }
}
