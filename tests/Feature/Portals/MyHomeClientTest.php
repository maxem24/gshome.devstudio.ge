<?php

namespace Tests\Feature\Portals;

use App\Models\PortalAccount;
use App\Models\User;
use App\Portals\Exceptions\PortalAuthFailed;
use App\Portals\Exceptions\PortalException;
use App\Portals\Exceptions\PortalNotFound;
use App\Portals\Exceptions\PortalOutcomeUnknown;
use App\Portals\Exceptions\PortalRejected;
use App\Portals\Exceptions\PortalUnavailable;
use App\Portals\ListingDraft;
use App\Portals\MyHome\MyHomeAuth;
use App\Portals\MyHome\MyHomeClient;
use App\Portals\MyHome\MyHomeMapper;
use App\Portals\PhotoFetcher;
use App\Portals\Portal;
use App\Portals\PortalClients;
use Illuminate\Cache\ArrayStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\RealEstateFake;
use Tests\TestCase;

class MyHomeClientTest extends TestCase
{
    use RefreshDatabase;

    private const AUTH_URL = 'accounts.tnet.ge/api/ka/user/auth';

    private const UUID = '0a1b2c3d-0000-4000-8000-000000000001';

    private const DRAFT_ID = '64a1b2c3d4e5f60718293a4b';

    private PortalAccount $account;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PhotoFetcher::class, new PhotoFetcher(fn () => ['93.184.216.34']));
        $this->account = PortalAccount::factory()->for(User::factory())->portal(Portal::MyHome)->create(['login' => 'agent@example.test', 'password' => 'secret-pass-123']);
        Cache::flush();
        RealEstateFake::seedPortalCodes(); // flush стёр таблицы кодов порталов
    }

    /** @return array<string, mixed> */
    private function fixture(string $name): array
    {
        return json_decode((string) file_get_contents(base_path("tests/Fixtures/portals/myhome/{$name}.json")), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param  array<string, mixed>  $o */
    private function draft(array $o = []): ListingDraft
    {
        return new ListingDraft(...array_replace([
            'dealType' => 'sale', 'propertyType' => 'apartment',
            'city' => 'tbilisi', 'district' => 'Vake', 'subdistrict' => '12',
            'street' => 'Chavchavadze', 'streetNumber' => '5', 'lat' => 41.7, 'lng' => 44.8,
            'areaTotal' => 80.0, 'rooms' => 3, 'bedrooms' => 2, 'floor' => 4, 'floorsTotal' => 9,
            'condition' => 'white_frame', 'buildingStatus' => 'new_building',
            'priceGel' => 100000.0, 'priceUsd' => 37000.0, 'currency' => 'USD',
            'description' => 'Nice flat', 'photoUrls' => ['https://photos.example.test/a.jpg'], 'amenitySlugs' => [],
            'contactName' => 'Agent Nino', 'contactPhone' => '555000111',
        ], $o));
    }

    private function fakeAll(array $extra = []): void
    {
        Http::fake($extra + [
            self::AUTH_URL => Http::response($this->fixture('auth')),
            'photos.example.test/*' => Http::response('JPEGBYTES', 200, ['Content-Type' => 'image/jpeg']),
            'static-api-statements.tnet.ge/v1/files/upload-image' => Http::response($this->fixture('upload')),
            'api-statements.tnet.ge/v1/statements/create' => Http::response($this->fixture('create')),
            'api-statements.tnet.ge/v1/statements/drafts/create' => Http::response($this->fixture('draft-create')),
            'api-statements.tnet.ge/v1/statements/drafts/update/*' => Http::response($this->fixture('draft-update')),
            'api-statements.tnet.ge/v1/statements/drafts/delete/*' => Http::response($this->fixture('draft-delete')),
            'api-statements.tnet.ge/v1/statements/edit/*' => Http::response($this->fixture('edit')),
            'api-statements.tnet.ge/v1/statements/update/*' => Http::response($this->fixture('update')),
            'api-statements.tnet.ge/v1/locations/cities' => Http::response($this->fixture('cities')),
            'api-statements.tnet.ge/v1/users/statements*' => Http::response($this->fixture('cabinet-list')),
            'api-statements.tnet.ge/v1/statements/delete/' => Http::response($this->fixture('delete')),
        ]);
    }

    private function auth(): MyHomeAuth
    {
        return new MyHomeAuth($this->account);
    }

    private function client(): MyHomeClient
    {
        $client = PortalClients::for(Portal::MyHome, $this->account);
        $this->assertInstanceOf(MyHomeClient::class, $client);

        return $client;
    }

    private function authCalls(): int
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), self::AUTH_URL))->count();
    }

    public function test_login_posts_credentials_with_browser_user_agent(): void
    {
        $this->fakeAll();
        $this->assertSame('FAKE.ACCESS.TOKEN', $this->auth()->token());

        Http::assertSent(fn (Request $r) => str_contains($r->url(), self::AUTH_URL)
            && $r->method() === 'POST'
            && $r->data() === ['Email' => 'agent@example.test', 'Password' => 'secret-pass-123', 'token' => '', 'Continue' => 'https://www.myhome.ge/']
            && str_contains($r->header('User-Agent')[0], 'Mozilla/5.0'));
    }

    public function test_token_is_cached_between_calls(): void
    {
        $this->fakeAll();
        $this->client()->publish($this->draft());
        $this->client()->publish($this->draft());

        $this->assertSame(1, $this->authCalls());
        $this->assertSame('FAKE.ACCESS.TOKEN', Cache::get('portals:myhome:token:'.$this->account->id.':1'));
    }

    public function test_publish_uploads_each_photo_then_creates_once_with_required_headers(): void
    {
        $this->fakeAll();
        $draft = $this->draft(['photoUrls' => ['https://photos.example.test/a.jpg', 'https://photos.example.test/b.jpg']]);

        $ref = $this->client()->publish($draft);

        $this->assertSame(self::UUID, $ref->externalId);
        $this->assertSame('https://www.myhome.ge/pr/26700001/', $ref->url);
        $uploads = Http::recorded(fn (Request $r) => str_contains($r->url(), 'upload-image'))->values();
        $creates = Http::recorded(fn (Request $r) => str_contains($r->url(), 'statements/create'))->values();
        $this->assertCount(2, $uploads);
        $this->assertCount(1, $creates);

        foreach ([$uploads[0][0], $creates[0][0]] as $r) {
            $this->assertSame('FAKE.ACCESS.TOKEN', $r->header('Global-Authorization')[0]);
            $this->assertSame('myhome', $r->header('x-website-key')[0]);
            $this->assertSame('myhome', $r->header('x-referrer-key')[0]);
            $this->assertSame('ka', $r->header('locale')[0]);
            $this->assertStringContainsString('Mozilla/5.0', $r->header('User-Agent')[0]);
            $this->assertTrue($r->isMultipart());
        }
        $fields = $this->multipart($creates[0][0]);
        $this->assertSame('900001', $fields['images[0][image_id]']);
        $this->assertSame('900001', $fields['images[1][image_id]']);
        $this->assertSame('https://static-api-statements.tnet.ge/uploads/202611/20261129/statements/fake0001.webp', $fields['images[0][url]']);
        $this->assertSame('1', $fields['deal_type_id']);
        $this->assertSame('2', $fields['websites[0]']);
        $this->assertSame('555000111', $fields['phone_number']);
        $this->assertSame('Agent Nino', $fields['ka[owner_name]']);
        $this->assertSame('Nice flat', $fields['ka[comment]']);
        $this->assertSame('2', $fields['bedroom_type_id']);
        $this->assertSame('2', $fields['currency_id']);
        $this->assertSame('37000', $fields['total_price']);
        $this->assertArrayNotHasKey('street_id', $fields);
        $this->assertArrayNotHasKey('location_id', $fields);
        $this->assertArrayNotHasKey('urban_id', $fields);
        $this->assertSame('Vake, Chavchavadze', $fields['ka[address]']);
        $this->assertSame('5', $fields['ka[street_number]']);
        $this->assertSame('JPEGBYTES', $this->uploadedFile($uploads[0][0]));
        $this->assertSame('1', $this->multipart($uploads[0][0])['type']);
    }

    public function test_address_without_district_is_only_the_street(): void
    {
        $this->fakeAll();
        $this->client()->publish($this->draft(['district' => null, 'street' => 'Rustaveli', 'streetNumber' => '1']));

        $fields = $this->multipart(Http::recorded(fn (Request $r) => str_contains($r->url(), 'statements/create'))->sole()[0]);
        $this->assertSame('Rustaveli', $fields['ka[address]']);
        $this->assertSame('1', $fields['ka[street_number]']);
    }

    public function test_published_ref_response_has_no_secrets(): void
    {
        $this->fakeAll();
        $ref = $this->client()->publish($this->draft());

        $this->assertStringNotContainsString('must-not-be-stored', json_encode($ref->response));
        $this->assertStringNotContainsString('FAKE.ACCESS.TOKEN', json_encode($ref->response));
    }

    public function test_401_triggers_one_relogin_and_retry(): void
    {
        $this->fakeAll(['api-statements.tnet.ge/v1/locations/cities' => Http::sequence()->push([], 401)->push($this->fixture('cities'))]);

        $this->assertTrue($this->client()->health());
        $this->assertSame(2, $this->authCalls());
    }

    public function test_second_401_is_auth_failed(): void
    {
        $this->fakeAll(['api-statements.tnet.ge/v1/statements/edit/*' => Http::response([], 401)]);

        try {
            $this->client()->update('26700001', $this->draft());
            $this->fail('PortalAuthFailed expected');
        } catch (PortalAuthFailed $e) {
            $this->assertStringNotContainsString('secret-pass-123', $e->getMessage());
        }
        $this->assertSame(2, $this->authCalls());
    }

    public function test_cloudflare_1010_is_unavailable_with_clear_text(): void
    {
        $this->fakeAll(['api-statements.tnet.ge/v1/statements/create' => Http::response('error code: 1010', 403)]);

        $this->expectException(PortalUnavailable::class);
        $this->expectExceptionMessage('Cloudflare');
        $this->client()->publish($this->draft());
    }

    public function test_cloudflare_block_page_on_upload_names_cloudflare_and_photo(): void
    {
        $this->fakeAll(['static-api-statements.tnet.ge/v1/files/upload-image' => Http::response('<title>Attention Required! | Cloudflare</title>', 403)]);

        try {
            $this->client()->publish($this->draft());
            $this->fail('ожидали PortalException');
        } catch (PortalException $e) {
            $this->assertStringContainsString('Cloudflare', $e->getMessage());
            $this->assertStringContainsString('фото', $e->getMessage());
        }
    }

    public function test_login_rejected_is_auth_failed_without_secrets(): void
    {
        $this->fakeAll([self::AUTH_URL => Http::response(['message' => 'bad'], 401)]);

        try {
            $this->client()->publish($this->draft());
            $this->fail('PortalAuthFailed expected');
        } catch (PortalAuthFailed $e) {
            $this->assertStringNotContainsString('secret-pass-123', $e->getMessage());
            $this->assertStringNotContainsString('agent@example.test', $e->getMessage());
        }
    }

    /** @return array<string, array{mixed}> */
    public static function createOutcomeUnknown(): array
    {
        return [
            'обрыв или таймаут' => ['timeout'],
            '5xx' => [502],
            '2xx без id' => [['data' => ['status' => 'ok']]],
            '2xx не JSON' => ['<html>ok</html>'],
        ];
    }

    /** Запрос create ушёл, а id нет: объявление могло появиться — повторять нельзя (иначе дубль). */
    #[DataProvider('createOutcomeUnknown')]
    public function test_create_without_answer_or_id_is_outcome_unknown(mixed $answer): void
    {
        $this->fakeAll(['api-statements.tnet.ge/v1/statements/create' => match (true) {
            $answer === 'timeout' => fn () => throw new ConnectionException('timeout'),
            is_int($answer) => Http::response('', $answer),
            default => Http::response($answer),
        }]);

        try {
            $this->client()->publish($this->draft());
            $this->fail('PortalOutcomeUnknown expected');
        } catch (PortalOutcomeUnknown $e) {
            $this->assertNull($e->externalId);
            $this->assertStringContainsString('проверьте', $e->getMessage());
        }
        // Без повтора: Http::fake не записывает запрос, на котором бросили ConnectionException.
        $this->assertCount($answer === 'timeout' ? 0 : 1, Http::recorded(fn (Request $r) => str_contains($r->url(), 'statements/create')));
    }

    public function test_failures_outside_create_keep_their_mapping(): void
    {
        $this->fakeAll(['static-api-statements.tnet.ge/v1/files/upload-image' => Http::response('', 503)]);
        try {
            $this->client()->publish($this->draft());
            $this->fail('PortalUnavailable expected');
        } catch (PortalOutcomeUnknown) {
            $this->fail('upload failure is not an unknown outcome');
        } catch (PortalUnavailable) {
        }

        $this->fakeAll(['api-statements.tnet.ge/v1/statements/update/*' => fn () => throw new ConnectionException('timeout')]);
        $this->expectException(PortalUnavailable::class);
        $this->client()->update('26700001', $this->draft());
    }

    public function test_422_is_rejected_with_field_and_message(): void
    {
        $this->fakeAll(['api-statements.tnet.ge/v1/statements/create' => Http::response($this->fixture('errors-422'), 422)]);

        try {
            $this->client()->publish($this->draft());
            $this->fail('PortalRejected expected');
        } catch (PortalRejected $e) {
            $this->assertStringContainsString('phone_number', $e->getMessage());
            $this->assertStringContainsString('The phone number is invalid.', $e->getMessage());
            $this->assertSame(['phone_number' => ['The phone number is invalid.']], $e->errors);
        }
    }

    public function test_422_with_nested_messages_is_rejected_not_crashed(): void
    {
        $this->fakeAll(['api-statements.tnet.ge/v1/statements/create' => Http::response(['errors' => ['images' => [['Bad image.'], 'Too few.'], 'price' => 'Required.']], 422)]);

        try {
            $this->client()->publish($this->draft());
            $this->fail('PortalRejected expected');
        } catch (PortalRejected $e) {
            $this->assertSame(['images' => ['Bad image.', 'Too few.'], 'price' => ['Required.']], $e->errors);
            $this->assertStringContainsString('images: Bad image., Too few.', $e->getMessage());
        }
    }

    public function test_publish_without_coordinates_or_condition_is_rejected_before_any_request(): void
    {
        $this->fakeAll();

        try {
            $this->client()->publish($this->draft(['lat' => null, 'condition' => null]));
            $this->fail('PortalRejected expected');
        } catch (PortalRejected $e) {
            $this->assertStringContainsString('координаты', $e->getMessage());
            $this->assertStringContainsString('состояние', $e->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_422_list_of_triples_is_read_per_field(): void
    {
        $this->fakeAll(['api-statements.tnet.ge/v1/statements/create' => Http::response(['errors' => [['validation', 'latitude', 'The latitude field is required.'], ['validation', 'condition_id', 'The condition id field is required.']]], 422)]);

        try {
            $this->client()->publish($this->draft());
            $this->fail('PortalRejected expected');
        } catch (PortalRejected $e) {
            $this->assertSame(['latitude' => ['The latitude field is required.'], 'condition_id' => ['The condition id field is required.']], $e->errors);
        }
    }

    public function test_house_form_sends_yard_area_apartment_does_not(): void
    {
        $house = (new MyHomeMapper)->toFormFields($this->draft(['propertyType' => 'house', 'yardArea' => 1000.0]), []);
        $flat = (new MyHomeMapper)->toFormFields($this->draft(['yardArea' => 1000.0]), []);

        $this->assertSame('1000', $house['yard_area']);
        $this->assertSame('2', $house['real_estate_type_id']);
        $this->assertArrayNotHasKey('yard_area', $flat);
    }

    public function test_sale_sends_can_exchanged_rent_does_not(): void
    {
        $sale = (new MyHomeMapper)->toFormFields($this->draft(['dealType' => 'sale']), []);
        $rent = (new MyHomeMapper)->toFormFields($this->draft(['dealType' => 'rent']), []);

        $this->assertSame('0', $sale['can_exchanged']);
        $this->assertArrayNotHasKey('can_exchanged', $rent);
    }

    public function test_422_triple_as_keyed_object_is_read_per_field(): void
    {
        $this->fakeAll(['api-statements.tnet.ge/v1/statements/create' => Http::response(['errors' => [['type' => 'validation', 'field' => 'can_exchanged', 'message' => 'Required.']]], 422)]);

        try {
            $this->client()->publish($this->draft());
            $this->fail('PortalRejected expected');
        } catch (PortalRejected $e) {
            $this->assertSame(['can_exchanged' => ['Required.']], $e->errors);
        }
    }

    public function test_update_reads_edit_then_puts_full_57_key_body(): void
    {
        $this->fakeAll();
        $this->client()->update('26700001', $this->draft(['description' => 'New text', 'rooms' => 3, 'bedrooms' => 2]));

        $put = Http::recorded(fn (Request $r) => $r->method() === 'PUT')->values();
        $this->assertCount(1, $put);
        /** @var Request $r */
        $r = $put[0][0];
        $this->assertStringEndsWith('/v1/statements/update/26700001', $r->url());
        $this->assertSame('FAKE.ACCESS.TOKEN', $r->header('Global-Authorization')[0]);
        $body = $r->data();
        $this->assertCount(57, $body);
        $this->assertSame(1, $body['duration_id']);
        $this->assertArrayHasKey('bedroom_type_id', $body);
        $this->assertSame(2, $body['bedroom_type_id']);
        $this->assertSame(3, $body['room_type_id']);
        $this->assertSame('New text', $body['ka']['comment']);
        $this->assertSame('Agent Nino', $body['ru']['owner_name']);
        $this->assertSame('555000111', $body['phone_number']);
        $this->assertSame('3697', $body['street_id']);
        $this->assertSame(113105541, $body['images'][0]['image_id']);
        $this->assertArrayNotHasKey('title', $body);
        $this->assertArrayNotHasKey('id', $body);
        Http::assertSent(fn (Request $q) => $q->method() === 'GET' && str_ends_with($q->url(), '/v1/statements/edit/26700001'));
    }

    public function test_update_keeps_portal_side_values_the_draft_does_not_own(): void
    {
        $edit = $this->fixture('edit');
        $edit['data']['statement'] = array_replace($edit['data']['statement'], [
            'youtube_link' => 'https://youtu.be/abc', '3d_url' => 'https://tour.example.test/1', 'rs_code' => 'RS-77',
            'project_type_id' => '3', 'is_phone_number_visible' => false, 'appear_rs_code' => true, 'price_type_id' => 4,
        ]);
        $this->fakeAll(['api-statements.tnet.ge/v1/statements/edit/*' => Http::response($edit)]);

        $this->client()->update('26700001', $this->draft());

        $body = Http::recorded(fn (Request $r) => $r->method() === 'PUT')->values()[0][0]->data();
        $this->assertSame('https://youtu.be/abc', $body['youtube_link']);
        $this->assertSame('https://tour.example.test/1', $body['3d_url']);
        $this->assertSame('RS-77', $body['rs_code']);
        $this->assertSame('3', $body['project_type_id']);
        $this->assertFalse($body['is_phone_number_visible']);
        $this->assertTrue($body['appear_rs_code']);
        $this->assertSame(4, $body['price_type_id']);
        $this->assertSame('555000111', $body['phone_number']); // а draft-поля по-прежнему применяются
    }

    public function test_update_sends_null_bedrooms_explicitly_when_unknown(): void
    {
        $this->fakeAll();
        $this->client()->update('26700001', $this->draft(['bedrooms' => null]));

        $r = Http::recorded(fn (Request $r) => $r->method() === 'PUT')->values()[0][0];
        $this->assertArrayHasKey('bedroom_type_id', $r->data());
        $this->assertNull($r->data()['bedroom_type_id']);
    }

    public function test_remove_posts_numeric_id_from_cabinet_list(): void
    {
        $this->fakeAll();

        $this->client()->remove('0a1b2c3d-0000-4000-8000-000000000001');

        $r = Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/v1/statements/delete/'))->values()[0][0];
        $this->assertSame('POST', $r->method());
        $this->assertSame(['identificators' => [26700001]], $r->data());
    }

    public function test_remove_of_statement_missing_in_cabinet_sends_nothing(): void
    {
        $this->fakeAll();

        try {
            $this->client()->remove('00000000-0000-4000-8000-00000000dead');
            $this->fail('PortalException expected');
        } catch (PortalException $e) {
            $this->assertStringContainsString('кабинете', $e->getMessage());
        }
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/statements/delete/'));
    }

    public function test_fetch_404_is_typed_not_found_and_the_job_decides_about_removal(): void
    {
        $this->fakeAll(['api-statements.tnet.ge/v1/statements/edit/*' => Http::response(['result' => false], 404)]);

        // «Снято» решает задание по версии учётки (PortalAction::fetched), а не клиент по тексту ошибки.
        $this->expectException(PortalNotFound::class);
        $this->client()->fetch(self::UUID);
    }

    public function test_any_404_is_portal_not_found_and_still_a_portal_exception(): void
    {
        $this->fakeAll(['api-statements.tnet.ge/v1/statements/drafts/delete/*' => Http::response('', 404)]);

        try {
            $this->client()->deleteDraft(self::DRAFT_ID);
            $this->fail('PortalNotFound expected');
        } catch (PortalNotFound $e) {
            $this->assertInstanceOf(PortalException::class, $e);
        }
    }

    /** @return array<string, array{0: int, 1: string}> */
    public static function cabinetStatuses(): array
    {
        return [
            'текущее' => [2, 'active'], 'истекает' => [6, 'active'], 'не оплачено' => [3, 'unpaid'], 'черновик' => [8, 'draft'],
            'заблокировано' => [5, 'removed'], 'истекло' => [7, 'removed'], 'выключено' => [9, 'removed'],
            'неизвестный код' => [42, 'moderation'],
        ];
    }

    #[DataProvider('cabinetStatuses')]
    public function test_cabinet_status_codes_map_and_unknown_code_is_moderation_not_removed(int $code, string $status): void
    {
        $list = $this->fixture('cabinet-list');
        $list['data']['data'][1]['website_status_id_by_website']['2']['status_id'] = $code;
        $this->fakeAll(['api-statements.tnet.ge/v1/users/statements*' => Http::response($list)]);
        $log = Log::spy();

        $this->assertSame($status, $this->client()->fetch(self::UUID)->status);

        if ($status === 'moderation') {
            $log->shouldHaveReceived('warning')->once()->withArgs(fn (string $m) => str_contains($m, '(42)'));
        } else {
            $log->shouldNotHaveReceived('warning');
        }
    }

    public function test_cabinet_lookup_pages_through_until_the_statement_is_found(): void
    {
        $other = ['uuid' => 'ffffffff-0000-4000-8000-000000000009', 'id' => 26600000, 'website_status_id_by_website' => ['2' => ['status_id' => 2]]];
        $ours = ['uuid' => self::UUID, 'id' => 26700001, 'website_status_id_by_website' => ['2' => ['status_id' => 7]]];
        $this->fakeAll(['api-statements.tnet.ge/v1/users/statements*' => function (Request $r) use ($other, $ours) {
            $page = (int) ($r->data()['page'] ?? 1);

            return Http::response(['result' => true, 'data' => ['current_page' => $page, 'last_page' => 3, 'data' => $page === 3 ? [$other, $ours] : [$other]]]);
        }]);

        $listing = $this->client()->fetch(self::UUID);

        $this->assertSame('26700001', $listing->number);
        $this->assertSame('removed', $listing->status); // 7 — истекло
        $this->assertCount(3, Http::recorded(fn (Request $r) => str_contains($r->url(), '/v1/users/statements')));
    }

    public function test_cabinet_lookup_stops_at_last_page(): void
    {
        $this->fakeAll(['api-statements.tnet.ge/v1/users/statements*' => Http::response(['result' => true, 'data' => ['current_page' => 1, 'last_page' => 1, 'data' => []]])]);

        $this->assertNull($this->client()->fetch(self::UUID)->number);
        $this->assertCount(1, Http::recorded(fn (Request $r) => str_contains($r->url(), '/v1/users/statements')));
    }

    public function test_fetch_reads_number_and_unpaid_status_from_cabinet(): void
    {
        $list = $this->fixture('cabinet-list');
        $list['data']['data'][1]['website_status_id_by_website']['2']['status_id'] = 3;
        $this->fakeAll(['api-statements.tnet.ge/v1/users/statements*' => Http::response($list)]);

        $listing = $this->client()->fetch('0a1b2c3d-0000-4000-8000-000000000001');

        $this->assertSame('unpaid', $listing->status);
        $this->assertSame('26700001', $listing->number);
        $this->assertSame('https://www.myhome.ge/pr/26700001/', $listing->url);
    }

    public function test_health_logs_in_and_reads_cities_only(): void
    {
        $this->fakeAll();
        $this->assertTrue($this->client()->health());
        Http::assertNotSent(fn (Request $r) => $r->method() !== 'GET' && ! str_contains($r->url(), self::AUTH_URL));
    }

    public function test_verify_throws_auth_failed_when_login_rejected(): void
    {
        $this->fakeAll([self::AUTH_URL => Http::response([], 401)]);
        $this->expectException(PortalAuthFailed::class);
        $this->client()->verify();
    }

    public function test_health_false_when_login_fails(): void
    {
        $this->fakeAll([self::AUTH_URL => Http::response([], 401)]);
        $this->assertFalse($this->client()->health());
    }

    /** Замок входа держит другой процесс дольше ожидания: PortalUnavailable без секретов, health() — false. */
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
            $this->assertStringNotContainsString('agent@example.test', $e->getMessage());
        }
        $this->assertFalse($this->client()->health());
        $this->assertSame(0, $this->authCalls());
    }

    /** Замок живёт дольше самого долгого входа (таймаут запроса), иначе второй процесс войдёт параллельно. */
    public function test_login_lock_outlives_the_login_timeout(): void
    {
        $seen = null;
        $this->fakeAll([self::AUTH_URL => function () use (&$seen) {
            /** @var ArrayStore $store */
            $store = Cache::getStore();
            $seen = $store->locks[$this->auth()->cacheKey().':lock']['expiresAt'] ?? null;

            return Http::response($this->fixture('auth'));
        }]);

        $this->auth()->token();

        $this->assertNotNull($seen);
        $this->assertTrue($seen->greaterThan(now()->addSeconds((int) config('services.myhome.timeout', 30))));
    }

    public function test_portal_is_myhome(): void
    {
        $this->assertSame(Portal::MyHome, $this->client()->portal());
    }

    public function test_draft_without_phone_is_rejected_before_any_http(): void
    {
        $this->fakeAll();
        try {
            $this->client()->publish($this->draft(['contactPhone' => '']));
            $this->fail('PortalRejected expected');
        } catch (PortalRejected) {
        }
        Http::assertNothingSent();
    }

    public function test_unknown_deal_type_is_rejected_before_any_http(): void
    {
        $this->fakeAll();
        foreach (['', 'barter'] as $deal) {
            try {
                $this->client()->publish($this->draft(['dealType' => $deal]));
                $this->fail('PortalRejected expected');
            } catch (PortalRejected) {
            }
            try {
                $this->client()->update('1', $this->draft(['dealType' => $deal]));
                $this->fail('PortalRejected expected');
            } catch (PortalRejected) {
            }
        }
        Http::assertNothingSent();
    }

    public function test_types_without_portal_id_are_rejected_before_any_http(): void
    {
        $this->fakeAll();
        foreach (['no_such_type', ''] as $type) {
            foreach ([fn () => $this->client()->publish($this->draft(['propertyType' => $type])),
                fn () => $this->client()->update('1', $this->draft(['propertyType' => $type]))] as $call) {
                try {
                    $call();
                    $this->fail("PortalRejected expected for «{$type}»");
                } catch (PortalRejected $e) {
                    $this->assertStringContainsString('не поддерживается порталом', $e->getMessage());
                }
            }
        }
        Http::assertNothingSent();
    }

    public function test_type_with_a_portal_id_is_published_not_only_apartments(): void
    {
        $this->fakeAll();

        $this->client()->publish($this->draft(['propertyType' => 'house']));

        $creates = Http::recorded(fn (Request $r) => str_contains($r->url(), 'statements/create'))->values();
        $this->assertSame('2', $this->multipart($creates[0][0])['real_estate_type_id']); // дом у MyHome — 2 (portal-codes)
    }

    public function test_mapper_omits_unknown_ids(): void
    {
        $fields = (new MyHomeMapper)->toFormFields($this->draft(['condition' => 'nonsense', 'buildingStatus' => null]), []);

        $this->assertArrayNotHasKey('condition_id', $fields);
        $this->assertArrayNotHasKey('status_id', $fields);
        $this->assertSame('1', $fields['deal_type_id']);
    }

    public function test_unknown_city_is_rejected_before_any_request(): void
    {
        $this->fakeAll();

        try {
            $this->client()->saveDraft($this->draft(['city' => '']), null);
            $this->fail('PortalRejected expected');
        } catch (PortalRejected $e) {
            $this->assertStringContainsString('город', $e->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_save_draft_creates_without_ever_touching_statements_create(): void
    {
        $this->fakeAll();

        $id = $this->client()->saveDraft($this->draft(), null);

        $this->assertSame(self::DRAFT_ID, $id);
        $calls = Http::recorded(fn (Request $r) => str_contains($r->url(), 'drafts/create'))->values();
        $this->assertCount(1, $calls);
        $this->assertSame('POST', $calls[0][0]->method());
        $this->assertTrue($calls[0][0]->isMultipart());
        $fields = $this->multipart($calls[0][0]);
        $this->assertSame('Nice flat', $fields['ka[comment]']);
        $this->assertSame('1', $this->multipart(Http::recorded(fn (Request $r) => str_contains($r->url(), 'upload-image'))->values()[0][0])['type']);
        // Review Focus 1: черновик не публикует.
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/statements/create'));
    }

    /** @return array<string, array{mixed}> */
    public static function draftAnswers(): array
    {
        return [
            'без id' => [['result' => true, 'data' => []]],
            'не JSON' => ['<html>ok</html>'],
            'ответ 422' => [422],
            'ответ 500' => [500],
        ];
    }

    /** Любой исход saveDraft: statements/create не вызван. */
    #[DataProvider('draftAnswers')]
    public function test_save_draft_never_calls_create_whatever_the_answer(mixed $answer): void
    {
        $this->fakeAll(['api-statements.tnet.ge/v1/statements/drafts/create' => is_int($answer) ? Http::response([], $answer) : Http::response($answer)]);

        try {
            $this->client()->saveDraft($this->draft(), null);
            $this->fail('exception expected');
        } catch (PortalException) {
        }
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/statements/create'));
    }

    public function test_save_draft_with_id_puts_to_update(): void
    {
        $this->fakeAll();

        $id = $this->client()->saveDraft($this->draft(), self::DRAFT_ID);

        $this->assertSame(self::DRAFT_ID, $id);
        $put = Http::recorded(fn (Request $r) => $r->method() === 'PUT')->values();
        $this->assertCount(1, $put);
        $this->assertStringEndsWith('/v1/statements/drafts/update/'.self::DRAFT_ID, $put[0][0]->url());
        $this->assertSame('Nice flat', $this->multipart($put[0][0])['ka[comment]']);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'drafts/create') || str_ends_with($r->url(), '/statements/create'));
    }

    public function test_save_draft_rejects_unpublishable_draft_before_http(): void
    {
        $this->fakeAll();
        try {
            $this->client()->saveDraft($this->draft(['contactPhone' => '']), null);
            $this->fail('PortalRejected expected');
        } catch (PortalRejected) {
        }
        Http::assertNothingSent();
    }

    public function test_delete_draft_posts_to_delete(): void
    {
        $this->fakeAll();
        $this->client()->deleteDraft(self::DRAFT_ID);

        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/v1/statements/drafts/delete/'.self::DRAFT_ID));
    }

    public function test_publish_draft_creates_reads_number_then_deletes_draft(): void
    {
        $this->fakeAll();

        $ref = $this->client()->publishDraft(self::DRAFT_ID, $this->draft());

        $this->assertSame(self::UUID, $ref->externalId);
        $this->assertSame('26700001', $ref->number);
        $this->assertSame('https://www.myhome.ge/pr/26700001/', $ref->url);
        $this->assertStringNotContainsString('must-not-be-stored', json_encode($ref->response));
        $urls = Http::recorded()->map(fn (array $p) => $p[0]->method().' '.preg_replace('~^https://~', '', $p[0]->url()))->values()->all();
        $create = array_search('POST api-statements.tnet.ge/v1/statements/create', $urls, true);
        // Номер — из списка кабинета: в create и edit его нет (снято 30.11.2026).
        $list = array_key_first(array_filter($urls, fn (string $u) => str_starts_with($u, 'GET api-statements.tnet.ge/v1/users/statements')));
        $delete = array_search('POST api-statements.tnet.ge/v1/statements/drafts/delete/'.self::DRAFT_ID, $urls, true);
        $this->assertNotFalse($create);
        $this->assertNotNull($list);
        $this->assertNotFalse($delete);
        $this->assertTrue($create < $list && $list < $delete);
    }

    public function test_publish_draft_missing_number_is_not_an_error(): void
    {
        // Свежего объявления нет на первой странице кабинета.
        $this->fakeAll(['api-statements.tnet.ge/v1/users/statements*' => Http::response(['result' => true, 'data' => ['data' => []]])]);

        $ref = $this->client()->publishDraft(self::DRAFT_ID, $this->draft());

        $this->assertSame(self::UUID, $ref->externalId);
        $this->assertNull($ref->url);
        $this->assertNull($ref->number);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'drafts/delete/'));
    }

    public function test_publish_draft_survives_cabinet_list_failure_and_still_deletes_draft(): void
    {
        $this->fakeAll(['api-statements.tnet.ge/v1/users/statements*' => Http::response('', 404)]);

        $ref = $this->client()->publishDraft(self::DRAFT_ID, $this->draft());

        $this->assertSame(self::UUID, $ref->externalId);
        $this->assertNull($ref->url);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'drafts/delete/'));
    }

    /** @return array<string, array{0: string}> */
    public static function cabinetListFailures(): array
    {
        return ['ответ 500' => ['500'], 'обрыв связи' => ['connection'], 'вход не принят (401 дважды)' => ['401'], 'Cloudflare 1010' => ['1010']];
    }

    /** Объявление уже создано: никакой сбой списка кабинета не теряет uuid и не мешает удалить черновик (C1). */
    #[DataProvider('cabinetListFailures')]
    public function test_publish_draft_keeps_the_created_uuid_whatever_the_cabinet_list_does(string $failure): void
    {
        $this->fakeAll(['api-statements.tnet.ge/v1/users/statements*' => match ($failure) {
            '500' => Http::response('down', 500),
            'connection' => fn () => throw new ConnectionException('timeout'),
            '401' => Http::response(['message' => 'Unauthenticated.'], 401),
            default => Http::response('error code: 1010', 403), // Cloudflare 1010
        }]);

        $ref = $this->client()->publishDraft(self::DRAFT_ID, $this->draft());

        $this->assertSame(self::UUID, $ref->externalId);
        $this->assertNull($ref->number);
        $this->assertNull($ref->url);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'drafts/delete/'.self::DRAFT_ID));
    }

    public function test_publish_draft_calls_before_create_after_photos_and_right_before_create(): void
    {
        $this->fakeAll();
        $sentBefore = null;

        $this->client()->publishDraft(self::DRAFT_ID, $this->draft(), function () use (&$sentBefore): void {
            $sentBefore = Http::recorded()->map(fn (array $p) => $p[0]->url())->values()->all();
        });

        $this->assertNotNull($sentBefore);
        $this->assertNotEmpty(array_filter($sentBefore, fn (string $u) => str_contains($u, 'upload-image')));
        $this->assertEmpty(array_filter($sentBefore, fn (string $u) => str_contains($u, 'statements/create')));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v1/statements/create'));
    }

    public function test_publish_draft_does_not_send_create_when_before_create_throws(): void
    {
        $this->fakeAll();

        try {
            $this->client()->publishDraft(self::DRAFT_ID, $this->draft(), fn () => throw new PortalException('cache down'));
            $this->fail('PortalException expected');
        } catch (PortalException $e) {
            $this->assertNotInstanceOf(PortalOutcomeUnknown::class, $e);
        }
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/v1/statements/create'));
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'drafts/delete/'));
    }

    public function test_publish_draft_failure_of_delete_keeps_the_result(): void
    {
        $this->fakeAll(['api-statements.tnet.ge/v1/statements/drafts/delete/*' => Http::response('', 500)]);

        $ref = $this->client()->publishDraft(self::DRAFT_ID, $this->draft());

        $this->assertSame(self::UUID, $ref->externalId);
    }

    public function test_publish_draft_create_failure_keeps_the_draft(): void
    {
        $this->fakeAll(['api-statements.tnet.ge/v1/statements/create' => Http::response($this->fixture('errors-422'), 422)]);

        $this->expectException(PortalRejected::class);
        try {
            $this->client()->publishDraft(self::DRAFT_ID, $this->draft());
        } finally {
            Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'drafts/delete/'));
        }
    }

    public function test_publish_draft_unknown_outcome_keeps_the_draft(): void
    {
        $this->fakeAll(['api-statements.tnet.ge/v1/statements/create' => Http::response('', 502)]);

        try {
            $this->client()->publishDraft(self::DRAFT_ID, $this->draft());
            $this->fail('PortalOutcomeUnknown expected');
        } catch (PortalOutcomeUnknown) {
        }
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'drafts/delete/'));
    }

    public function test_fetch_maps_edit_to_portal_listing(): void
    {
        $this->fakeAll();

        $listing = $this->client()->fetch(self::UUID);

        $this->assertSame('active', $listing->status);
        $this->assertSame(1, $listing->photoCount);
        $this->assertSame('26700001', $listing->number);
        $this->assertSame('https://www.myhome.ge/pr/26700001/', $listing->url);
        $this->assertEqualsCanonicalizing([
            'priceGel' => 1300.0, 'currency' => 'GEL', 'description' => 'old comment',
            'rooms' => 2, 'bedrooms' => 1, 'areaTotal' => 60.0, 'floor' => 1, 'floorsTotal' => 5,
        ], $listing->fields);
        Http::assertSent(fn (Request $r) => $r->method() === 'GET' && str_ends_with($r->url(), '/v1/statements/edit/'.self::UUID));
    }

    public function test_fetch_usd_price_goes_to_price_usd(): void
    {
        $edit = $this->fixture('edit');
        $edit['data']['statement']['currency_id'] = 2;
        $edit['data']['statement']['bedroom_type_id'] = null;
        $this->fakeAll(['api-statements.tnet.ge/v1/statements/edit/*' => Http::response($edit)]);

        $fields = $this->client()->fetch(self::UUID)->fields;

        $this->assertSame(1300.0, $fields['priceUsd']);
        $this->assertSame('USD', $fields['currency']);
        $this->assertArrayNotHasKey('priceGel', $fields);
        $this->assertArrayNotHasKey('bedrooms', $fields);
    }

    /** @return array<string, array{mixed}> */
    public static function unknownCurrencies(): array
    {
        return ['null' => [null], 'неизвестный id' => [99]];
    }

    #[DataProvider('unknownCurrencies')]
    public function test_fetch_drops_price_when_currency_is_unknown(mixed $currencyId): void
    {
        $edit = $this->fixture('edit');
        $edit['data']['statement']['currency_id'] = $currencyId;
        $this->fakeAll(['api-statements.tnet.ge/v1/statements/edit/*' => Http::response($edit)]);

        $fields = $this->client()->fetch(self::UUID)->fields;

        foreach (['priceGel', 'priceUsd', 'currency'] as $key) {
            $this->assertArrayNotHasKey($key, $fields);
        }
        $this->assertSame(2, $fields['rooms']);
    }

    public function test_fetch_without_statement_throws(): void
    {
        $this->fakeAll(['api-statements.tnet.ge/v1/statements/edit/*' => Http::response(['data' => []])]);
        $this->expectException(PortalException::class);
        $this->client()->fetch(self::UUID);
    }

    /** @return array<string, string> */
    private function multipart(Request $r): array
    {
        $out = [];
        foreach ($r->data() as $part) {
            $out[$part['name']] = (string) $part['contents'];
        }

        return $out;
    }

    private function uploadedFile(Request $r): string
    {
        foreach ($r->data() as $part) {
            if ($part['name'] === 'image') {
                return (string) $part['contents'];
            }
        }

        return '';
    }
}
