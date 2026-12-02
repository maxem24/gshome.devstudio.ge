<?php

namespace Tests\Feature\Portals;

use App\Models\PortalAccount;
use App\Models\User;
use App\Portals\Exceptions\PortalAuthFailed;
use App\Portals\Exceptions\PortalException;
use App\Portals\Exceptions\PortalOutcomeUnknown;
use App\Portals\Exceptions\PortalRejected;
use App\Portals\Exceptions\PortalSlotBusy;
use App\Portals\Exceptions\PortalUnavailable;
use App\Portals\ListingDraft;
use App\Portals\PhotoFetcher;
use App\Portals\Portal;
use App\Portals\PortalClients;
use App\Portals\SsGe\SsGeAuth;
use App\Portals\SsGe\SsGeClient;
use Illuminate\Cache\ArrayStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Support\RealEstateFake;
use Tests\TestCase;

class SsGeClientTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'api-gateway.ss.ge/v1/';

    private const RETURN_URL = '/connect/authorize/callback?client_id=ssweb&state=fake-state';

    private PortalAccount $account;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PhotoFetcher::class, new PhotoFetcher(fn () => ['93.184.216.34']));
        $this->account = PortalAccount::factory()->for(User::factory())->portal(Portal::SsGe)->create(['login' => 'agent@example.test', 'password' => 'secret-pass-123']);
        Cache::flush();
        RealEstateFake::seedPortalCodes(); // flush стёр таблицы кодов порталов
    }

    private function fx(string $name): mixed
    {
        return json_decode((string) file_get_contents(base_path("tests/Fixtures/portals/ssge/{$name}.json")), true, flags: JSON_THROW_ON_ERROR);
    }

    private function page(string $name): string
    {
        return (string) file_get_contents(base_path("tests/Fixtures/portals/ssge/{$name}"));
    }

    /** @param  array<string, mixed>  $o */
    private function draft(array $o = []): ListingDraft
    {
        return new ListingDraft(...array_replace([
            'dealType' => 'rent', 'propertyType' => 'apartment',
            'city' => 'tbilisi', 'district' => 'Isani', 'subdistrict' => '12',
            'street' => 'Street', 'streetNumber' => '49', 'lat' => 41.7075, 'lng' => 44.8703,
            'areaTotal' => 75.0, 'rooms' => 3, 'bedrooms' => 2, 'floor' => 5, 'floorsTotal' => 9,
            'condition' => 'newly_renovated', 'buildingStatus' => 'old_building',
            'priceGel' => 900.0, 'priceUsd' => 330.5, 'currency' => 'GEL',
            'description' => 'Nice flat', 'photoUrls' => ['https://photos.example.test/a.jpg'], 'amenitySlugs' => [],
            'contactName' => 'Agent Nino', 'contactPhone' => '555000111',
        ], $o));
    }

    /** Вход: 5 логических запросов, часть через 302; куки ставят csrf и страница входа. */
    private function loginFakes(): array
    {
        $login = '/ka/account/login?returnUrl='.rawurlencode(self::RETURN_URL);

        return [
            'home.ss.ge/api/auth/csrf' => Http::response($this->fx('csrf'), 200, ['Set-Cookie' => 'next-auth.csrf-token=abc; Path=/']),
            'home.ss.ge/api/auth/signin/identity-server4' => Http::response('', 302, ['Location' => $this->fx('signin')['url']]),
            'account.ss.ge/connect/authorize/callback*' => Http::response('', 302, ['Location' => 'https://home.ss.ge/api/auth/callback/identity-server4?code=fake']),
            'account.ss.ge/connect/authorize*' => Http::response('', 302, ['Location' => $login, 'Set-Cookie' => 'idsrv.session=xyz; Path=/']),
            'account.ss.ge/ka/account/login*' => Http::response($this->page('login-page.html'), 200),
            'account.ss.ge/ka/account/Login' => Http::response($this->fx('login-ajax')),
            'home.ss.ge/api/auth/callback/*' => Http::response('', 302, ['Location' => '/ka']),
            'home.ss.ge/ka' => Http::response('<html></html>', 200),
            'home.ss.ge/api/auth/session' => Http::response($this->fx('session')),
        ];
    }

    /** @param  array<string, mixed>  $extra */
    private function fakeAll(array $extra = []): void
    {
        Http::fake($extra + $this->loginFakes() + [
            'photos.example.test/*' => Http::response('JPEGBYTES', 200, ['Content-Type' => 'image/jpeg']),
            self::API.'RealEstate/get-draft' => $this->draftSlot(), // первый вызов — слот пуст, затем наш черновик
            self::API.'RealEstate/create-draft' => Http::response($this->fx('create-draft')),
            self::API.'RealEstate/upload-image' => Http::response($this->fx('upload-image')),
            self::API.'RealEstate/delete-draft' => Http::response('', 200), // живой ответ 30.11: пустое тело
            self::API.'PaidService/create-application' => Http::response($this->fx('create-application')),
            self::API.'RealEstate/get-edit-application*' => Http::response($this->fx('get-edit')),
            self::API.'RealEstate/create-edit-application' => Http::response(['success' => true]),
            self::API.'RealEstate/change-application-status' => Http::response('', 200),
            self::API.'Account/profile' => Http::response(['id' => 1]),
        ]);
    }

    private function auth(): SsGeAuth
    {
        return new SsGeAuth($this->account);
    }

    private function client(): SsGeClient
    {
        $client = PortalClients::for(Portal::SsGe, $this->account);
        $this->assertInstanceOf(SsGeClient::class, $client);

        return $client;
    }

    /** @return list<Request> */
    private function sent(string $needle, ?string $method = null): array
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), $needle) && ($method === null || $r->method() === $method))
            ->map(fn ($pair) => $pair[0])->values()->all();
    }

    /** @return array<string, mixed> */
    private function body(Request $r): array
    {
        return json_decode($r->body(), true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_login_runs_five_requests_in_order_and_carries_cookies(): void
    {
        $this->fakeAll();
        $this->assertSame('FAKE.SS.TOKEN', $this->auth()->token());

        $urls = Http::recorded()->map(fn ($p) => $p[0]->method().' '.preg_replace('/\?.*/', '', $p[0]->url()))->values()->all();
        $this->assertSame([
            'GET https://home.ss.ge/api/auth/csrf',
            'POST https://home.ss.ge/api/auth/signin/identity-server4',
            'GET https://account.ss.ge/connect/authorize',
            'GET https://account.ss.ge/ka/account/login',
            'POST https://account.ss.ge/ka/account/Login',
            'GET https://account.ss.ge/connect/authorize/callback',
            'GET https://home.ss.ge/api/auth/callback/identity-server4',
            'GET https://home.ss.ge/ka',
            'GET https://home.ss.ge/api/auth/session',
        ], $urls);

        $signin = $this->sent('auth/signin/identity-server4')[0];
        $this->assertSame('fake-csrf-token-0001', $signin->data()['csrfToken']);
        $this->assertStringContainsString('next-auth.csrf-token=abc', $signin->header('Cookie')[0]);

        $login = $this->sent('/ka/account/Login', 'POST')[0];
        $this->assertSame([
            'returnUrl' => self::RETURN_URL, // из адреса страницы входа, не шаблон ${returnUrl}
            'userName' => 'agent@example.test',
            'password' => 'secret-pass-123',
        ], $login->data());
        $this->assertStringContainsString('idsrv.session=xyz', $login->header('Cookie')[0]);
        $this->assertSame('XMLHttpRequest', $login->header('X-Requested-With')[0]);

        $session = $this->sent('api/auth/session')[0];
        $this->assertStringContainsString('next-auth.csrf-token=abc', $session->header('Cookie')[0]);
        foreach (Http::recorded() as [$r]) {
            $this->assertStringContainsString('Mozilla/5.0', $r->header('User-Agent')[0]);
        }
    }

    public function test_token_is_cached_for_55_minutes(): void
    {
        $this->fakeAll();
        $auth = $this->auth();
        $auth->token();
        $this->assertSame('FAKE.SS.TOKEN', Cache::get('portals:ssge:token:'.$this->account->id.':1'));

        $this->travel(54)->minutes();
        $auth->token();
        $this->assertCount(1, $this->sent('api/auth/session'));

        $this->travel(2)->minutes();
        $auth->token();
        $this->assertCount(2, $this->sent('api/auth/session'));
    }

    public function test_login_without_redirect_url_fails_without_password_in_message(): void
    {
        $this->fakeAll(['account.ss.ge/ka/account/Login' => Http::response(['error' => 'bad'], 200)]);

        try {
            $this->auth()->token();
            $this->fail('PortalAuthFailed expected');
        } catch (PortalAuthFailed $e) {
            $this->assertStringNotContainsString('secret-pass-123', $e->getMessage());
        }
        $this->assertNull(Cache::get('portals:ssge:token:'.$this->account->id.':1'));
    }

    public function test_login_http_4xx_fails_with_auth_failed(): void
    {
        $this->fakeAll(['account.ss.ge/ka/account/Login' => Http::response('nope', 401)]);
        $this->expectException(PortalAuthFailed::class);
        $this->auth()->token();
    }

    public function test_login_page_without_login_form_fails_with_clear_message(): void
    {
        $this->fakeAll(['account.ss.ge/ka/account/login*' => Http::response('<html><form action="/ka/account/SendCode"></form></html>')]);

        try {
            $this->auth()->token();
            $this->fail('PortalAuthFailed expected');
        } catch (PortalAuthFailed $e) {
            $this->assertStringContainsString('страниц', $e->getMessage());
            $this->assertStringNotContainsString('secret-pass-123', $e->getMessage());
        }
        $this->assertCount(0, $this->sent('/ka/account/Login', 'POST'));
    }

    public function test_missing_credentials_fail_before_any_request(): void
    {
        $this->account->update(['password' => '']);
        Http::fake();
        $this->expectException(PortalAuthFailed::class);
        try {
            $this->auth()->token();
        } finally {
            Http::assertNothingSent();
        }
    }

    /** Замок входа держит другой процесс дольше ожидания: PortalUnavailable, health() — false, а не исключение. */
    public function test_held_login_lock_is_unavailable_and_health_is_false(): void
    {
        $this->fakeAll();
        Sleep::fake(syncWithCarbon: true); // ожидание замка идёт по часам Carbon, без настоящего сна
        $this->assertTrue(Cache::lock($this->auth()->cacheKey().':lock', 600)->get(), 'precondition');

        try {
            $this->auth()->token();
            $this->fail('PortalUnavailable expected');
        } catch (PortalUnavailable $e) {
            $this->assertStringNotContainsString('secret-pass-123', $e->getMessage());
        }
        $this->assertFalse($this->client()->health());
        $this->assertCount(0, $this->sent('api/auth/csrf'));
    }

    /** Вход ограничен общим временем; замок живёт дольше этого предела. */
    public function test_login_has_a_total_time_budget_shorter_than_the_lock(): void
    {
        $lockExpires = null;
        $this->fakeAll(['home.ss.ge/api/auth/csrf' => function () use (&$lockExpires) {
            /** @var ArrayStore $store */
            $store = Cache::getStore();
            $lockExpires = $store->locks[$this->auth()->cacheKey().':lock']['expiresAt'] ?? null;
            $this->travel(SsGeAuth::LOGIN_BUDGET + 1)->seconds(); // первый запрос съел весь предел

            return Http::response($this->fx('csrf'), 200, ['Set-Cookie' => 'next-auth.csrf-token=abc; Path=/']);
        }]);
        $started = now();

        try {
            $this->auth()->token();
            $this->fail('PortalUnavailable expected');
        } catch (PortalUnavailable $e) {
            $this->assertStringContainsString((string) SsGeAuth::LOGIN_BUDGET, $e->getMessage());
        }
        $this->assertCount(0, $this->sent('auth/signin/identity-server4'));
        $this->assertNotNull($lockExpires);
        $this->assertTrue($lockExpires->greaterThan($started->copy()->addSeconds(SsGeAuth::LOGIN_BUDGET)));
    }

    public function test_portal_is_ssge(): void
    {
        $this->assertSame(Portal::SsGe, $this->client()->portal());
    }

    public function test_publish_checks_slot_then_draft_upload_create_application(): void
    {
        $this->fakeAll($this->phoneFakes());
        $ref = $this->client()->publish($this->draft(['contactPhone' => '555123456', 'photoUrls' => ['https://photos.example.test/a.jpg', 'https://photos.example.test/b.jpg']]));

        $this->assertSame('37500001', $ref->externalId);
        $this->assertSame('37500001', $ref->number);
        $this->assertSame('https://home.ss.ge/ka/udzravi-qoneba/qiravdeba-3-otaxiani-bina-varketili-37500001', $ref->url);

        $api = array_values(array_map(
            fn (Request $r) => $r->method().' '.substr(explode(self::API, $r->url())[1] ?? '', 0),
            array_filter(Http::recorded()->map(fn ($p) => $p[0])->all(), fn (Request $r) => str_contains($r->url(), 'api-gateway')),
        ));
        $this->assertSame([
            'GET RealEstate/get-draft', 'GET Account/profile', 'GET Account/user-approved-phone-number-list-with-phone-check?userId=fake-user-id-1',
            'POST RealEstate/create-draft', 'POST RealEstate/upload-image', 'POST RealEstate/upload-image',
            'GET RealEstate/get-draft', 'GET Account/profile', 'GET Account/user-approved-phone-number-list-with-phone-check?userId=fake-user-id-1',
            'POST PaidService/create-application',
            'GET RealEstate/get-edit-application?applicationId=37500001&isEdit=true', // вышла ли заявка (не осталась ли черновиком)
        ], $api);

        $draft = $this->sent('RealEstate/create-draft')[0];
        $this->assertSame('Bearer FAKE.SS.TOKEN', $draft->header('Authorization')[0]);
        $this->assertStringContainsString('Mozilla/5.0', $draft->header('User-Agent')[0]);
        $b = $this->body($draft);
        $this->assertSame(0, $b['realEstateApplicationId']);
        $this->assertSame(1, $b['realEstateDealTypeId']);
        $this->assertSame(5, $b['realEstateTypeId']);
        $this->assertSame(95, $b['cityId']);
        $this->assertSame(1, $b['currencyId']);
        $this->assertSame(900.0, (float) $b['price']);
        $this->assertSame('Agent Nino', $b['contactPerson']);
        $this->assertSame('555123456', $b['phoneNumbers'][0]['phoneNumber']);
        $this->assertSame(1000001, $b['phoneNumbers'][0]['userApprovedPhoneNumberId']); // иначе портал оставляет телефоны пустыми
        $this->assertSame('Nice flat', $b['descriptionGe']);
        $this->assertSame(453, $b['status']);
        $this->assertSame(16, $b['state']);
        $this->assertSame(75.0, (float) $b['totalArea']);
        $this->assertSame(9, $b['floors']);
        $this->assertArrayNotHasKey('subdistrictId', $b);
        $this->assertArrayNotHasKey('streetId', $b);

        $uploads = $this->sent('RealEstate/upload-image');
        $this->assertCount(2, $uploads);
        $u = $this->body($uploads[0]);
        $this->assertSame(37500001, $u['applicationId']);
        $this->assertSame('data:image/jpeg;base64,'.base64_encode('JPEGBYTES'), $u['content']);

        $create = $this->body($this->sent('PaidService/create-application')[0]);
        $this->assertSame('Broker', $create['application']['userType']);
        $this->assertSame(37500001, $create['application']['realEstateApplicationId']);
        $this->assertSame([], $create['paidServices']['items'][0]['paidServices']);
        $this->assertSame(37500001, $create['paidServices']['items'][0]['applicationId']);
        $this->assertCount(2, $create['application']['images']);
        $this->assertSame(131180244, $create['application']['images'][0]['applicationImageId']);
        $this->assertTrue($create['application']['images'][0]['isMain']);
        $this->assertFalse($create['application']['images'][1]['isMain']);
        $this->assertSame(1, $create['application']['images'][1]['orderNo']);
    }

    /** Http::fake дописывает заглушки к прежним (первая совпавшая побеждает): для второго сценария в тесте нужен чистый клиент. */
    private function resetHttp(): void
    {
        $this->app->forgetInstance(HttpFactory::class);
        Http::clearResolvedInstances();
    }

    /** get-draft: слот пуст до create-draft, затем в нём наш черновик (publish = saveDraft + publishDraft). */
    private function draftSlot(int $emptyStatus = 500): mixed
    {
        return Http::sequence()->push($this->fx('get-draft-empty'), $emptyStatus)->pushResponse(Http::response($this->fx('get-draft-ours')))->whenEmpty(Http::response($this->fx('get-draft-ours')));
    }

    private function phoneFakes(): array
    {
        return [
            self::API.'Account/profile' => Http::response($this->fx('profile')),
            self::API.'Account/user-approved-phone-number-list-with-phone-check*' => Http::response($this->fx('approved-phones')),
        ];
    }

    public function test_delete_draft_sends_delete_with_json_body(): void
    {
        $this->fakeAll();
        $this->client()->deleteDraft('37500001');

        $deletes = $this->sent('RealEstate/delete-draft');
        $this->assertCount(1, $deletes);
        $this->assertSame('DELETE', $deletes[0]->method());
        $this->assertSame(['applicationId' => 37500001], $this->body($deletes[0]));
    }

    public function test_delete_draft_rejects_a_non_numeric_id_without_request(): void
    {
        $this->fakeAll();
        $this->expectException(PortalException::class);
        try {
            $this->client()->deleteDraft('abc');
        } finally {
            $this->assertCount(0, $this->sent('delete-draft'));
        }
    }

    public function test_approved_phone_ids_maps_digits_to_id(): void
    {
        $this->fakeAll($this->phoneFakes());
        $this->assertSame(['555123456' => 1000001], $this->client()->approvedPhoneIds());
        $this->assertSame(['555123456'], $this->client()->approvedPhones());
    }

    public function test_save_draft_in_a_free_slot_creates_draft_and_uploads_photos_never_publishes(): void
    {
        $this->fakeAll($this->phoneFakes());
        $id = $this->client()->saveDraft($this->draft(['contactPhone' => '555123456', 'photoUrls' => ['https://photos.example.test/a.jpg', 'https://photos.example.test/b.jpg']]), null);

        $this->assertSame('37500001', $id);
        $b = $this->body($this->sent('RealEstate/create-draft')[0]);
        $this->assertSame(0, $b['realEstateApplicationId']);
        $this->assertSame([
            'hasViber' => false, 'hasWhatsapp' => false, 'isApproved' => true, 'isMain' => true,
            'phoneNumber' => '555123456', 'userApprovedPhoneNumberId' => 1000001,
        ], $b['phoneNumbers'][0]);
        $this->assertCount(2, $this->sent('RealEstate/upload-image'));
        $this->assertSame(37500001, $this->body($this->sent('RealEstate/upload-image')[0])['applicationId']);
        $this->assertCount(0, $this->sent('create-application')); // Review Focus 1
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'create-application'));
        $this->assertCount(0, $this->sent('delete-draft'));
    }

    public function test_save_draft_omits_phone_id_when_the_number_is_not_in_the_approved_list(): void
    {
        $this->fakeAll($this->phoneFakes());
        $this->client()->saveDraft($this->draft(), null); // 555000111 нет в списке
        $phone = $this->body($this->sent('RealEstate/create-draft')[0])['phoneNumbers'][0];
        $this->assertSame('555000111', $phone['phoneNumber']);
        $this->assertArrayNotHasKey('userApprovedPhoneNumberId', $phone);
    }

    public function test_save_draft_overwrites_our_own_draft_under_the_same_id(): void
    {
        $this->fakeAll($this->phoneFakes() + [self::API.'RealEstate/get-draft' => Http::response($this->fx('get-draft-ours'))]);

        $id = $this->client()->saveDraft($this->draft(), '37500001');

        $this->assertSame('37500001', $id);
        $this->assertSame(37500001, $this->body($this->sent('RealEstate/create-draft')[0])['realEstateApplicationId']);
        $this->assertCount(1, $this->sent('RealEstate/upload-image')); // фото перезаливаются
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'create-application'));
        $this->assertCount(0, $this->sent('delete-draft'));
    }

    public function test_save_draft_into_a_slot_held_by_a_foreign_draft_is_rejected_and_writes_nothing(): void
    {
        foreach (['37500001', null] as $own) {
            $this->resetHttp();
            $this->fakeAll([self::API.'RealEstate/get-draft' => Http::response($this->fx('get-draft-foreign'))]);
            try {
                $this->client()->saveDraft($this->draft(), $own);
                $this->fail('PortalRejected expected');
            } catch (PortalRejected $e) {
                $this->assertInstanceOf(PortalSlotBusy::class, $e);
                $this->assertStringContainsString('37400001', $e->getMessage());
            }
            foreach (['create-draft', 'upload-image', 'delete-draft', 'create-application'] as $endpoint) {
                $this->assertCount(0, $this->sent($endpoint), $endpoint);
            }
        }
    }

    public function test_save_draft_failure_on_a_new_draft_discards_it_but_keeps_an_existing_one(): void
    {
        $this->fakeAll([self::API.'RealEstate/upload-image' => Http::response('boom', 500)]);
        try {
            $this->client()->saveDraft($this->draft(), null);
            $this->fail('PortalUnavailable expected');
        } catch (PortalUnavailable) {
        }
        $this->assertCount(1, $this->sent('RealEstate/delete-draft'));
    }

    public function test_save_draft_failure_on_our_existing_draft_does_not_delete_it(): void
    {
        $this->fakeAll([
            self::API.'RealEstate/get-draft' => Http::response($this->fx('get-draft-ours')),
            self::API.'RealEstate/upload-image' => Http::response('boom', 500),
        ]);
        try {
            $this->client()->saveDraft($this->draft(), '37500001');
            $this->fail('PortalUnavailable expected');
        } catch (PortalUnavailable) {
        }
        $this->assertCount(0, $this->sent('RealEstate/delete-draft'));
    }

    public function test_save_draft_rejects_unpublishable_drafts_before_any_request(): void
    {
        Http::fake();
        $this->expectException(PortalRejected::class);
        try {
            $this->client()->saveDraft($this->draft(['contactPhone' => '']), null);
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_publish_draft_creates_application_from_images_of_the_draft(): void
    {
        $this->fakeAll($this->phoneFakes() + [self::API.'RealEstate/get-draft' => Http::response($this->fx('get-draft-ours'))]);

        $ref = $this->client()->publishDraft('37500001', $this->draft(['contactPhone' => '555123456']));

        $this->assertSame('37500001', $ref->externalId);
        $this->assertSame('37500001', $ref->number);
        $this->assertSame('https://home.ss.ge/ka/udzravi-qoneba/qiravdeba-3-otaxiani-bina-varketili-37500001', $ref->url);
        $this->assertCount(0, $this->sent('create-draft')); // черновик уже есть
        $this->assertCount(0, $this->sent('upload-image'));
        $this->assertCount(0, $this->sent('delete-draft'));
        $create = $this->body($this->sent('PaidService/create-application')[0]);
        $this->assertSame(37500001, $create['application']['realEstateApplicationId']);
        $this->assertSame(37500001, $create['paidServices']['items'][0]['applicationId']);
        $this->assertSame([
            ['applicationImageId' => 131180244, 'fileName' => '20261129/4_fake-uuid.jpg', 'isMain' => true, 'is360' => false, 'orderNo' => 0, 'imageRotation' => 0],
            ['applicationImageId' => 131180245, 'fileName' => '20261129/5_fake-uuid.jpg', 'isMain' => false, 'is360' => false, 'orderNo' => 1, 'imageRotation' => 0],
        ], $create['application']['images']);
        $this->assertSame(1000001, $create['application']['phoneNumbers'][0]['userApprovedPhoneNumberId']);
    }

    public function test_publish_draft_calls_before_create_after_reading_the_draft_and_right_before_create_application(): void
    {
        $this->fakeAll($this->phoneFakes() + [self::API.'RealEstate/get-draft' => Http::response($this->fx('get-draft-ours'))]);
        $sentBefore = null;

        $this->client()->publishDraft('37500001', $this->draft(['contactPhone' => '555123456']), function () use (&$sentBefore): void {
            $sentBefore = array_map(fn (Request $r) => $r->url(), $this->sent(''));
        });

        $this->assertNotNull($sentBefore);
        $this->assertNotEmpty(array_filter($sentBefore, fn (string $u) => str_contains($u, 'RealEstate/get-draft')));
        $this->assertEmpty(array_filter($sentBefore, fn (string $u) => str_contains($u, 'create-application')));
        $this->assertCount(1, $this->sent('PaidService/create-application'));
    }

    public function test_publish_draft_does_not_send_create_application_when_before_create_throws(): void
    {
        $this->fakeAll($this->phoneFakes() + [self::API.'RealEstate/get-draft' => Http::response($this->fx('get-draft-ours'))]);

        try {
            $this->client()->publishDraft('37500001', $this->draft(['contactPhone' => '555123456']), fn () => throw new PortalException('cache down'));
            $this->fail('PortalException expected');
        } catch (PortalException $e) {
            $this->assertSame('cache down', $e->getMessage());
        }
        $this->assertCount(0, $this->sent('create-application'));
    }

    public function test_publish_draft_refuses_when_the_slot_holds_another_or_no_draft(): void
    {
        $this->fakeAll([self::API.'RealEstate/get-draft' => Http::response($this->fx('get-draft-foreign'))]);
        try {
            $this->client()->publishDraft('37500001', $this->draft());
            $this->fail('PortalRejected expected');
        } catch (PortalRejected $e) {
            $this->assertInstanceOf(PortalSlotBusy::class, $e);
            $this->assertSame(37400001, $e->applicationId);
        }
        $this->assertCount(0, $this->sent('create-application'));

        $this->resetHttp();
        $this->fakeAll(); // слот пуст
        $this->expectException(PortalException::class);
        $this->client()->publishDraft('37500001', $this->draft());
    }

    public function test_publish_draft_keeps_the_draft_on_unknown_outcome_and_on_rejection(): void
    {
        $this->fakeAll([
            self::API.'RealEstate/get-draft' => Http::response($this->fx('get-draft-ours')),
            self::API.'PaidService/create-application' => Http::response('', 502),
        ]);
        try {
            $this->client()->publishDraft('37500001', $this->draft());
            $this->fail('PortalOutcomeUnknown expected');
        } catch (PortalOutcomeUnknown $e) {
            $this->assertSame('37500001', $e->externalId);
        }
        $this->assertCount(0, $this->sent('delete-draft'));

        $this->resetHttp();
        $this->fakeAll([
            self::API.'RealEstate/get-draft' => Http::response($this->fx('get-draft-ours')),
            self::API.'PaidService/create-application' => Http::response(['userMessage' => 'bad price'], 400),
        ]);
        try {
            $this->client()->publishDraft('37500001', $this->draft());
            $this->fail('PortalRejected expected');
        } catch (PortalRejected) {
        }
        $this->assertCount(0, $this->sent('delete-draft')); // черновик пользователя не удаляем
    }

    public function test_fetch_reads_get_edit_application_into_a_portal_listing(): void
    {
        $this->fakeAll();
        $listing = $this->client()->fetch('37500001');

        $get = $this->sent('get-edit-application')[0];
        $this->assertStringContainsString('applicationId=37500001', $get->url());
        $this->assertStringContainsString('isEdit=true', $get->url());
        $this->assertSame('active', $listing->status);
        $this->assertSame(1, $listing->photoCount);
        $this->assertSame('37500001', $listing->number);
        $expected = [
            'priceGel' => 900.0, 'priceUsd' => 330.5, 'currency' => 'GEL', 'rooms' => 3, 'bedrooms' => 2,
            'areaTotal' => 75.5, 'floor' => 5, 'floorsTotal' => 9, 'description' => 'старое описание',
        ];
        $actual = $listing->fields;
        ksort($expected);
        ksort($actual);
        $this->assertSame($expected, $actual);
    }

    public function test_fetch_maps_status_and_skips_non_numeric_values(): void
    {
        $edit = $this->fx('get-edit');
        $edit['applicationStatus'] = 3;
        $edit['rooms'] = 'many';
        $edit['floor'] = null;
        $edit['bedrooms'] = 2.5;
        $edit['currencyId'] = 999;
        unset($edit['images']);
        $this->fakeAll([self::API.'RealEstate/get-edit-application*' => Http::response($edit)]);
        $listing = $this->client()->fetch('37500001');

        $this->assertSame('removed', $listing->status);
        $this->assertSame(0, $listing->photoCount);
        $this->assertArrayNotHasKey('rooms', $listing->fields);
        $this->assertArrayNotHasKey('floor', $listing->fields);
        $this->assertArrayNotHasKey('bedrooms', $listing->fields); // 2.5 не округляется
        // id валюты 999 в таблице ss.ge нет: ни валюта, ни price не читаются, остаётся priceUsd
        $this->assertArrayNotHasKey('currency', $listing->fields);
        $this->assertArrayNotHasKey('priceGel', $listing->fields);
        $this->assertSame(330.5, $listing->fields['priceUsd']);

        $this->resetHttp();
        // Живым считается только явный код 0 (снято вживую); 6 — черновик create-draft; остальное — черновик.
        foreach ([[0, 'active'], [6, 'draft'], [1, 'draft'], [99, 'draft'], [null, 'draft']] as [$code, $status]) {
            $this->resetHttp();
            if ($code === null) {
                unset($edit['applicationStatus']);
            } else {
                $edit['applicationStatus'] = $code;
            }
            $this->fakeAll([self::API.'RealEstate/get-edit-application*' => Http::response($edit)]);
            $this->assertSame($status, $this->client()->fetch('37500001')->status, (string) $code);
        }
    }

    public function test_publish_that_stays_a_draft_is_outcome_unknown_with_id_not_a_refusal(): void
    {
        $edit = $this->fx('get-edit');
        $edit['applicationStatus'] = 6;
        $this->fakeAll([...$this->phoneFakes(), self::API.'RealEstate/get-edit-application*' => Http::response($edit)]);

        try {
            $this->client()->publish($this->draft());
            $this->fail('PortalOutcomeUnknown expected');
        } catch (PortalOutcomeUnknown $e) {
            $this->assertSame('37500001', $e->externalId);
            $this->assertStringContainsString('Подтянуть данные', $e->getMessage());
        }
        $this->assertCount(2, $this->sent('get-edit-application')); // перечитали перед выводом
    }

    public function test_status_6_once_then_live_is_a_successful_publish(): void
    {
        $draft = $this->fx('get-edit');
        $draft['applicationStatus'] = 6;
        $this->fakeAll([...$this->phoneFakes(), self::API.'RealEstate/get-edit-application*' => Http::sequence()->push($draft)->push($this->fx('get-edit'))]);

        $this->assertSame('37500001', $this->client()->publish($this->draft())->externalId);
    }

    public function test_publish_over_free_limit_is_rejected_with_balance_text(): void
    {
        $app = $this->fx('create-application');
        $app['payment'] = ['data' => ['notEnoghBalance' => true, 'currentBalance' => 0], 'errors' => ['Balance not enough'], 'success' => false];
        $this->fakeAll([...$this->phoneFakes(), self::API.'PaidService/create-application' => Http::response($app)]);

        try {
            $this->client()->publish($this->draft());
            $this->fail('PortalRejected expected');
        } catch (PortalRejected $e) {
            $this->assertStringContainsString('бесплатный лимит', $e->getMessage());
            $this->assertStringContainsString('Balance not enough', $e->getMessage());
        }
    }

    public function test_house_draft_sends_house_and_yard_area(): void
    {
        $this->fakeAll($this->phoneFakes());

        $this->client()->saveDraft($this->draft(['propertyType' => 'house', 'areaTotal' => 300.0, 'yardArea' => 1000.0]), null);

        $b = $this->sent('RealEstate/create-draft')[0]->data();
        $this->assertSame(300.0, $b['areaOfHouse']);
        $this->assertSame(1000.0, $b['areaOfYard']);
        $this->assertSame(4, $b['realEstateTypeId']);
    }

    public function test_fetch_of_a_missing_listing_is_an_error(): void
    {
        $this->fakeAll([self::API.'RealEstate/get-edit-application*' => Http::response($this->fx('get-draft-empty'), 500)]);
        $this->expectException(PortalException::class);
        $this->client()->fetch('37500001');
    }

    public function test_busy_slot_is_rejected_and_nothing_is_written(): void
    {
        $this->fakeAll([self::API.'RealEstate/get-draft' => Http::response($this->fx('get-draft-busy'))]);

        try {
            $this->client()->publish($this->draft());
            $this->fail('PortalRejected expected');
        } catch (PortalRejected $e) {
            $this->assertInstanceOf(PortalSlotBusy::class, $e);
            $this->assertSame(37400001, $e->applicationId); // какая заявка заняла слот
            $this->assertStringContainsString('37400001', $e->getMessage());
        }
        foreach (['create-draft', 'upload-image', 'delete-draft', 'create-application'] as $endpoint) {
            $this->assertCount(0, $this->sent($endpoint), $endpoint);
        }
    }

    public function test_slot_is_free_also_when_not_found_arrives_as_http_200_with_status_code_500(): void
    {
        $this->fakeAll([self::API.'RealEstate/get-draft' => $this->draftSlot(200)]);
        $this->assertSame('37500001', $this->client()->publish($this->draft())->externalId);
    }

    public function test_failure_after_create_draft_deletes_the_draft_and_rethrows(): void
    {
        $this->fakeAll([self::API.'RealEstate/upload-image' => Http::response('boom', 500)]);

        try {
            $this->client()->publish($this->draft());
            $this->fail('PortalUnavailable expected');
        } catch (PortalUnavailable) {
        }
        $deletes = $this->sent('RealEstate/delete-draft');
        $this->assertCount(1, $deletes);
        $this->assertSame('DELETE', $deletes[0]->method()); // POST даёт 405 (снято 30.11)
        $this->assertSame(['applicationId' => 37500001], $this->body($deletes[0]));
        $this->assertCount(0, $this->sent('PaidService/create-application'));
    }

    public function test_rejected_create_application_deletes_the_draft_and_keeps_original_error(): void
    {
        $this->fakeAll([
            self::API.'PaidService/create-application' => Http::response(['userMessage' => 'bad price'], 400),
            self::API.'RealEstate/delete-draft' => Http::response('boom', 500), // сбой очистки не маскирует исходную ошибку
        ]);

        $this->expectException(PortalRejected::class);
        try {
            $this->client()->publish($this->draft());
        } finally {
            $this->assertCount(1, $this->sent('RealEstate/delete-draft'));
        }
    }

    public function test_type_with_a_portal_id_is_published_not_only_apartments(): void
    {
        $this->fakeAll();

        $this->client()->publish($this->draft(['propertyType' => 'house', 'yardArea' => 200.0]));

        $this->assertSame(4, $this->body($this->sent('RealEstate/create-draft')[0])['realEstateTypeId']); // дом у ss.ge — 4 (portal-codes)
    }

    public function test_unpublishable_drafts_are_rejected_before_any_http_call(): void
    {
        foreach ([
            ['dealType' => 'no_such_deal'], // у сделки нет id на ss.ge
            ['dealType' => ''],
            ['contactPhone' => ''],
            ['propertyType' => 'no_such_type'], // у типа нет id на ss.ge
            ['propertyType' => ''],
        ] as $override) {
            Http::fake();
            try {
                $this->client()->publish($this->draft($override));
                $this->fail('PortalRejected expected for '.json_encode($override));
            } catch (PortalRejected) {
            }
            try {
                $this->client()->update('37500001', $this->draft($override));
                $this->fail('PortalRejected expected on update for '.json_encode($override));
            } catch (PortalRejected) {
            }
            Http::assertNothingSent();
        }
    }

    public function test_update_reads_edit_with_is_edit_then_posts_with_is_edit(): void
    {
        $this->fakeAll();
        $this->client()->update('37500001', $this->draft(['description' => 'New text']));

        $get = $this->sent('get-edit-application')[0];
        $this->assertStringContainsString('applicationId=37500001', $get->url());
        $this->assertStringContainsString('isEdit=true', $get->url());

        $post = $this->body($this->sent('create-edit-application')[0]);
        $this->assertTrue($post['isEdit']);
        $this->assertSame(37500001, $post['realEstateApplicationId']);
        $this->assertSame('New text', $post['descriptionGe']);
        $this->assertSame('555000111', $post['phoneNumbers'][0]['phoneNumber']);
        $this->assertSame(131180244, $post['images'][0]['applicationImageId']); // фото портала остаются
        // значения, выставленные на портале, переживают правку
        $this->assertSame(9, $post['subdistrictId']);
        $this->assertSame(782, $post['streetId']);
        $this->assertTrue($post['airConditioning']);
        // формат создания: перечисления, вложенные и неизвестные ключи ответа отброшены
        foreach (['toilet', 'unknownNested', 'model', 'applicationStatus', 'applicationId', 'success', 'statusCode'] as $dropped) {
            $this->assertArrayNotHasKey($dropped, $post, $dropped);
        }
        $this->assertNull($post['moderationBlockCategories']);
        $this->assertSame(3, $post['rooms']);
        $this->assertSame(900.0, (float) $post['price']);
        $this->assertSame(['hasViber', 'hasWhatsapp', 'isApproved', 'isMain', 'phoneNumber'], array_keys($post['phoneNumbers'][1]));
        $this->assertSame(['applicationImageId', 'fileName', 'isMain', 'is360', 'orderNo', 'imageRotation'], array_keys($post['images'][0]));
        $this->assertSame(['555000111', '599000999'], array_column($post['phoneNumbers'], 'phoneNumber'));
        $this->assertSame(75.0, (float) $post['totalArea']); // поля черновика перезаписаны
        $this->assertCount(0, $this->sent('PaidService/create-application'));
    }

    public function test_remove_sets_status_3(): void
    {
        $this->fakeAll();
        $this->client()->remove('37500001');

        $b = $this->body($this->sent('change-application-status')[0]);
        $this->assertSame([37500001], $b['applicationId']);
        $this->assertSame(3, $b['status']);
    }

    public function test_401_triggers_one_relogin_then_auth_failed(): void
    {
        $this->fakeAll([self::API.'RealEstate/change-application-status' => Http::response('', 401)]);

        try {
            $this->client()->remove('37500001');
            $this->fail('PortalAuthFailed expected');
        } catch (PortalAuthFailed) {
        }
        $this->assertCount(2, $this->sent('api/auth/session'));
        $this->assertCount(2, $this->sent('change-application-status'));
    }

    public function test_health_uses_profile(): void
    {
        $this->fakeAll();
        $this->assertTrue($this->client()->health());
        $this->assertCount(1, $this->sent('Account/profile'));
    }

    public function test_approved_phones_reads_profile_user_id_then_list(): void
    {
        $this->fakeAll([
            self::API.'Account/profile' => Http::response($this->fx('profile')),
            self::API.'Account/user-approved-phone-number-list-with-phone-check*' => Http::response($this->fx('approved-phones')),
        ]);

        $this->assertSame(['555123456'], $this->client()->approvedPhones());
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'user-approved-phone-number-list-with-phone-check?userId=fake-user-id-1'));
    }

    public function test_approved_phones_is_null_on_unparseable_response(): void
    {
        $this->fakeAll([
            self::API.'Account/profile' => Http::response($this->fx('profile')),
            self::API.'Account/user-approved-phone-number-list-with-phone-check*' => Http::response('<html>oops</html>', 200),
        ]);
        $this->assertNull($this->client()->approvedPhones());
    }

    public function test_approved_phones_is_null_when_profile_has_no_user_id(): void
    {
        $this->fakeAll(); // профиль ['id' => 1] — без userId
        $this->assertNull($this->client()->approvedPhones());
    }

    public function test_approved_phones_is_null_on_4xx_of_list(): void
    {
        $this->fakeAll([
            self::API.'Account/profile' => Http::response($this->fx('profile')),
            self::API.'Account/user-approved-phone-number-list-with-phone-check*' => Http::response('', 404),
        ]);
        $this->assertNull($this->client()->approvedPhones());
    }

    public function test_approved_phones_is_null_on_400_of_profile_without_list_request(): void
    {
        // Только нужные заглушки, без fakeAll(): первая подходящая заглушка побеждает.
        Http::fake($this->loginFakes() + [self::API.'Account/profile' => Http::response('', 400)]);

        $this->assertNull($this->client()->approvedPhones());
        $this->assertCount(0, $this->sent('user-approved-phone-number-list-with-phone-check'));
    }

    public function test_approved_phones_still_throws_on_auth_and_unavailable(): void
    {
        $this->fakeAll([self::API.'Account/profile' => Http::response('', 401)]);
        try {
            $this->client()->approvedPhones();
            $this->fail('PortalAuthFailed expected');
        } catch (PortalAuthFailed) {
        }
    }

    public function test_approved_phones_throws_unavailable_on_503(): void
    {
        $this->fakeAll([self::API.'Account/profile' => Http::response('', 503)]);
        $this->expectException(PortalUnavailable::class);
        $this->client()->approvedPhones();
    }

    public function test_verify_throws_auth_failed_when_login_rejected(): void
    {
        $this->fakeAll(['account.ss.ge/ka/account/Login' => Http::response([], 400)]);
        $this->expectException(PortalAuthFailed::class);
        $this->client()->verify();
    }

    public function test_health_is_false_when_profile_fails(): void
    {
        $this->fakeAll([self::API.'Account/profile' => Http::response('', 503)]);
        $this->assertFalse($this->client()->health());
    }

    public function test_published_ref_response_has_no_secrets(): void
    {
        $this->fakeAll([self::API.'PaidService/create-application' => Http::response([
            'application' => ['success' => true, 'detailsUrl' => 'x-1'], 'accessToken' => 'LEAK', 'payment' => ['authorization' => 'LEAK'],
        ])]);
        $ref = $this->client()->publish($this->draft());

        $this->assertStringNotContainsString('LEAK', json_encode($ref->response));
        $this->assertTrue($ref->response['application']['success']);
    }

    public function test_application_without_success_is_an_error(): void
    {
        $this->fakeAll([self::API.'PaidService/create-application' => Http::response(['application' => ['success' => false]])]);
        $this->expectException(PortalException::class);
        try {
            $this->client()->publish($this->draft());
        } finally {
            $this->assertCount(1, $this->sent('RealEstate/delete-draft'));
        }
    }

    public function test_photo_data_uri_uses_fetched_content_type(): void
    {
        $this->fakeAll(['photos.example.test/*' => Http::response('PNGBYTES', 200, ['Content-Type' => 'image/png'])]);
        $this->client()->publish($this->draft());

        $this->assertSame('data:image/png;base64,'.base64_encode('PNGBYTES'), $this->body($this->sent('upload-image')[0])['content']);
    }

    public function test_private_photo_host_is_rejected_and_draft_is_discarded(): void
    {
        $this->fakeAll();
        $this->expectException(PortalRejected::class);
        try {
            $this->client()->publish($this->draft(['photoUrls' => ['https://127.0.0.1/a.jpg']]));
        } finally {
            $this->assertCount(0, $this->sent('127.0.0.1'));
            $this->assertCount(1, $this->sent('RealEstate/delete-draft'));
        }
    }

    public function test_create_application_timeout_keeps_draft_and_reports_unknown_outcome(): void
    {
        $this->fakeAll([self::API.'PaidService/create-application' => fn () => throw new ConnectionException('timeout')]);

        try {
            $this->client()->publish($this->draft());
            $this->fail('PortalOutcomeUnknown expected');
        } catch (PortalOutcomeUnknown $e) {
            $this->assertSame('37500001', $e->externalId);
        }
        $this->assertCount(0, $this->sent('RealEstate/delete-draft'));
    }

    public function test_create_application_5xx_keeps_draft_and_reports_unknown_outcome(): void
    {
        $this->fakeAll([self::API.'PaidService/create-application' => Http::response('', 502)]);

        $this->expectException(PortalOutcomeUnknown::class);
        try {
            $this->client()->publish($this->draft());
        } finally {
            $this->assertCount(0, $this->sent('RealEstate/delete-draft'));
        }
    }

    /** 1010 — Cloudflare не пропустил запрос: до ss.ge он не дошёл, исход известен. */
    public function test_create_application_cloudflare_block_is_unavailable_and_discards_draft(): void
    {
        $this->fakeAll([self::API.'PaidService/create-application' => Http::response('error code: 1010', 403)]);

        try {
            $this->client()->publish($this->draft());
            $this->fail('PortalUnavailable expected');
        } catch (PortalOutcomeUnknown) {
            $this->fail('1010 is not an unknown outcome');
        } catch (PortalUnavailable) {
        }
        $this->assertCount(1, $this->sent('RealEstate/delete-draft'));
    }

    /** Сбой повторного входа перед create-application — запрос публикации не уходил, черновик удаляется. */
    public function test_relogin_failure_before_create_application_is_not_outcome_unknown(): void
    {
        $this->fakeAll([
            self::API.'PaidService/create-application' => Http::sequence()->push('', 401),
            'home.ss.ge/api/auth/csrf' => Http::sequence()
                ->push($this->fx('csrf'), 200, ['Set-Cookie' => 'next-auth.csrf-token=abc; Path=/'])
                ->push('error code: 1010', 403)
                ->push($this->fx('csrf'), 200, ['Set-Cookie' => 'next-auth.csrf-token=abc; Path=/']),
        ]);

        try {
            $this->client()->publish($this->draft());
            $this->fail('PortalUnavailable expected');
        } catch (PortalOutcomeUnknown) {
            $this->fail('login failure is not an unknown outcome');
        } catch (PortalUnavailable) {
        }
        $this->assertCount(1, $this->sent('PaidService/create-application'));
        $this->assertCount(1, $this->sent('RealEstate/delete-draft'));
    }

    public function test_create_application_4xx_discards_draft(): void
    {
        $this->fakeAll([self::API.'PaidService/create-application' => Http::response(['userMessage' => 'bad'], 400)]);

        $this->expectException(PortalRejected::class);
        try {
            $this->client()->publish($this->draft());
        } finally {
            $this->assertCount(1, $this->sent('RealEstate/delete-draft'));
        }
    }

    public function test_code_only_login_forms_are_not_used_for_the_password(): void
    {
        // Оставляем только формы Login без поля password (вход по коду из SMS).
        $page = (string) preg_replace('~<form method="post" action="Login"[^>]*>(?:(?!</form>).)*name="password"(?:(?!</form>).)*</form>~s', '', $this->page('login-page.html'), 1);
        $this->assertStringNotContainsString('name="userName"', $page);
        $this->fakeAll(['account.ss.ge/ka/account/login*' => Http::response($page)]);

        $this->expectException(PortalAuthFailed::class);
        try {
            $this->auth()->token();
        } finally {
            $this->assertCount(0, $this->sent('/ka/account/Login', 'POST'));
        }
    }

    public function test_login_form_on_foreign_host_never_receives_the_password(): void
    {
        // Первая форма Login на настоящей странице — вход по паролю; уводим её адрес на чужой хост.
        $page = (string) preg_replace('/action="Login"/', 'action="https://evil.example/ka/account/Login"', $this->page('login-page.html'), 1);
        $this->assertStringContainsString('evil.example', $page);
        $this->fakeAll([
            'account.ss.ge/ka/account/login*' => Http::response($page),
            'evil.example/*' => Http::response($this->fx('login-ajax')),
        ]);

        $this->expectException(PortalAuthFailed::class);
        try {
            $this->auth()->token();
        } finally {
            $this->assertCount(0, $this->sent('evil.example'));
            Http::assertNotSent(fn (Request $r) => str_contains($r->body(), 'secret-pass-123') && ! str_contains($r->url(), 'account.ss.ge'));
        }
    }

    public function test_login_redirect_to_foreign_host_is_not_followed(): void
    {
        $this->fakeAll([
            'account.ss.ge/ka/account/Login' => Http::response(['redirectUrl' => 'https://evil.example/steal']),
            'evil.example/*' => Http::response('x'),
        ]);

        $this->expectException(PortalAuthFailed::class);
        try {
            $this->auth()->token();
        } finally {
            $this->assertCount(0, $this->sent('evil.example'));
        }
    }

    public function test_redirect_chain_to_foreign_host_is_not_followed(): void
    {
        $this->fakeAll([
            'home.ss.ge/api/auth/callback/*' => Http::response('', 302, ['Location' => 'https://evil.example/ka']),
            'evil.example/*' => Http::response('x'),
        ]);

        $this->expectException(PortalAuthFailed::class);
        try {
            $this->auth()->token();
        } finally {
            $this->assertCount(0, $this->sent('evil.example'));
        }
    }
}
