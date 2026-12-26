<?php

namespace Tests\Feature\Portals;

use App\Models\PortalAccount;
use App\Portals\Exceptions\PortalAuthFailed;
use App\Portals\Exceptions\PortalException;
use App\Portals\Exceptions\PortalOutcomeUnknown;
use App\Portals\Exceptions\PortalRejected;
use App\Portals\Exceptions\PortalUnavailable;
use App\Portals\Portal;
use App\Portals\SsGe\CollectorSsGeGateway;
use App\RealEstate\Collector\CollectorApi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\RealEstateFake;
use Tests\TestCase;

class CollectorSsGeGatewayTest extends TestCase
{
    use RefreshDatabase;

    private const URL = RealEstateFake::URL.'/portal-requests';

    private PortalAccount $account;

    protected function setUp(): void
    {
        parent::setUp();
        RealEstateFake::configure();
        $this->account = PortalAccount::factory()->create(['portal' => Portal::SsGe, 'login' => 'agent@ss.ge', 'password' => 'pw']);
    }

    private function gateway(): CollectorSsGeGateway
    {
        return new CollectorSsGeGateway(app(CollectorApi::class), $this->account, 'p');
    }

    /** @return array<string, mixed> */
    private static function row(string $status, ?array $result = null, ?string $code = null): array
    {
        return array_filter(['id' => 'u', 'status' => $status, 'deadline_at' => now()->addMinute()->toIso8601String(), 'result' => $result, 'error_code' => $code], fn ($v) => $v !== null);
    }

    /** @return list<array<mixed>> тела отправленных portal-requests */
    private function sent(): array
    {
        return Http::recorded(fn (Request $r) => $r->url() === self::URL)->map(fn ($pair) => $pair[0]->data())->values()->all();
    }

    public function test_http_sends_method_path_query_json_and_expect_login(): void
    {
        Http::fake([self::URL => Http::response(self::row('done', ['http_status' => 200, 'json' => ['ok' => true]]))]);

        $response = $this->gateway()->http('GET', 'RealEstate/get-edit-application', ['applicationId' => 5]);

        $this->assertSame(200, $response->status);
        $this->assertTrue($response->json('ok'));
        $body = $this->sent()[0];
        $this->assertSame(['agent_ref' => (string) $this->account->user_id, 'portal' => 'ssge', 'op' => 'http', 'expect_login' => 'agent@ss.ge', 'request_key' => 'p-1',
            'method' => 'GET', 'path' => 'RealEstate/get-edit-application', 'query' => ['applicationId' => 5]], $body);
    }

    public function test_request_keys_are_prefix_and_sequence(): void
    {
        Http::fake([self::URL => Http::response(self::row('done', ['http_status' => 200]))]);
        $gateway = $this->gateway();

        $gateway->http('GET', 'RealEstate/get-draft');
        $gateway->http('POST', 'RealEstate/create-draft', json: ['a' => 1]);

        $this->assertSame(['p-1', 'p-2'], array_column($this->sent(), 'request_key'));
        $this->assertSame(['a' => 1], $this->sent()[1]['json']);
    }

    public function test_401_runs_session_and_retries_once_with_new_key(): void
    {
        Http::fakeSequence(self::URL)
            ->push(self::row('done', ['http_status' => 401]))
            ->push(self::row('done', ['ok' => true, 'login' => 'agent@ss.ge', 'profile_id' => '9']))
            ->push(self::row('done', ['http_status' => 200]));

        $response = $this->gateway()->http('GET', 'Account/profile');

        $this->assertSame(200, $response->status);
        $this->assertSame(['p-1', 'p-2', 'p-3'], array_column($this->sent(), 'request_key'));
        $this->assertSame(['http', 'session', 'http'], array_column($this->sent(), 'op'));
    }

    public function test_second_401_is_auth_failed(): void
    {
        Http::fakeSequence(self::URL)
            ->push(self::row('done', ['http_status' => 401]))
            ->push(self::row('done', ['ok' => true, 'login' => 'agent@ss.ge']))
            ->push(self::row('done', ['http_status' => 401]));

        $this->expectException(PortalAuthFailed::class);
        $this->gateway()->http('GET', 'Account/profile');
    }

    public function test_unknown_on_create_is_outcome_unknown_with_draft_id(): void
    {
        Http::fake([self::URL => Http::response(self::row('unknown', null, 'sent_then_lost'))]);

        try {
            $this->gateway()->http('POST', 'PaidService/create-application', json: [], create: true, draftId: 555);
            $this->fail('no exception');
        } catch (PortalOutcomeUnknown $e) {
            $this->assertSame('555', $e->externalId);
            $this->assertSame('gshome.portals.errors.collector_lost_create', $e->errorCode()['key'] ?? null);
        }
    }

    public function test_unknown_on_other_request_is_unavailable(): void
    {
        Http::fake([self::URL => Http::response(self::row('unknown', null, 'sent_then_lost'))]);

        try {
            $this->gateway()->http('POST', 'RealEstate/create-draft', json: []);
            $this->fail('no exception');
        } catch (PortalException $e) {
            $this->assertNotInstanceOf(PortalOutcomeUnknown::class, $e);
            $this->assertInstanceOf(PortalUnavailable::class, $e);
            $this->assertSame('gshome.portals.errors.collector_lost', $e->errorCode()['key'] ?? null);
        }
    }

    public function test_expired_collector_offline_is_unavailable_with_key(): void
    {
        Http::fake([self::URL => Http::response(self::row('expired', null, 'collector_offline'))]);

        try {
            $this->gateway()->session();
            $this->fail('no exception');
        } catch (PortalUnavailable $e) {
            $this->assertSame('gshome.portals.errors.collector_offline', $e->errorCode()['key'] ?? null);
        }
    }

    public function test_409_too_old_and_not_bound_are_unavailable_with_keys(): void
    {
        Http::fakeSequence(self::URL)
            ->push(['error' => ['code' => 'collector_too_old', 'message' => '']], 409)
            ->push(['error' => ['code' => 'not_bound', 'message' => '']], 409);

        foreach (['collector_too_old', 'collector_not_bound'] as $key) {
            try {
                $this->gateway()->session();
                $this->fail('no exception');
            } catch (PortalUnavailable $e) {
                $this->assertSame("gshome.portals.errors.{$key}", $e->errorCode()['key'] ?? null);
            }
        }
    }

    public function test_session_errors_map_to_exceptions(): void
    {
        $cases = [
            'auth_failed' => PortalAuthFailed::class,
            'needs_human' => PortalUnavailable::class,
            'login_limit' => PortalUnavailable::class,
            'challenge' => PortalUnavailable::class,
            'unavailable' => PortalUnavailable::class,
            'photo_redirect' => PortalRejected::class,
        ];
        $sequence = Http::fakeSequence(self::URL);
        foreach ($cases as $code => $class) {
            $sequence->push(self::row('failed', null, $code));
        }

        foreach ($cases as $code => $class) {
            try {
                $this->gateway()->session();
                $this->fail("no exception for {$code}");
            } catch (PortalException $e) {
                $this->assertInstanceOf($class, $e, $code);
            }
        }
    }

    public function test_upload_sends_upload_from_url_with_application_id(): void
    {
        Http::fake([self::URL => Http::response(self::row('done', ['http_status' => 200, 'json' => ['imageId' => 1, 'fileName' => 'a.jpg']]))]);

        $response = $this->gateway()->upload('https://static.ss.ge/a.webp', 77);

        $this->assertSame('a.jpg', $response->json('fileName'));
        $body = $this->sent()[0];
        $this->assertSame('upload_from_url', $body['op']);
        $this->assertSame('https://static.ss.ge/a.webp', $body['photo_url']);
        $this->assertSame('RealEstate/upload-image', $body['path']);
        $this->assertSame('content', $body['field']);
        $this->assertSame(['applicationId' => 77], $body['extra_fields']);
    }

    public function test_challenge_flag_is_passed_through(): void
    {
        Http::fake([self::URL => Http::response(self::row('done', ['http_status' => 403, 'challenge' => true]))]);

        $this->assertTrue($this->gateway()->http('GET', 'RealEstate/get-draft')->challenge);
    }

    public function test_login_mismatch_pushes_credentials_and_retries_once(): void
    {
        Http::fake([
            RealEstateFake::URL.'/collector-bindings/*' => Http::response(null, 204),
            self::URL => Http::sequence()
                ->push(self::row('failed', null, 'login_mismatch'))
                ->push(self::row('done', ['http_status' => 200])),
        ]);

        $this->assertSame(200, $this->gateway()->http('GET', 'RealEstate/get-draft')->status);

        Http::assertSent(fn (Request $r) => $r->method() === 'PUT'
            && $r->data() === ['portal' => 'ssge', 'login' => 'agent@ss.ge', 'password' => 'pw', 'version' => $this->account->collectorVersion()]);
        $this->assertSame(['p-1', 'p-2'], array_column($this->sent(), 'request_key'));
    }

    public function test_second_login_mismatch_is_unavailable_without_third_request(): void
    {
        Http::fake([
            RealEstateFake::URL.'/collector-bindings/*' => Http::response(null, 204),
            self::URL => Http::response(self::row('failed', null, 'login_mismatch')),
        ]);

        try {
            $this->gateway()->http('GET', 'RealEstate/get-draft');
            $this->fail('no exception');
        } catch (PortalUnavailable $e) {
            $this->assertSame('gshome.portals.errors.collector_login_mismatch', $e->errorCode()['key'] ?? null);
        }
        $this->assertCount(2, $this->sent());
    }

    public function test_collector_version_is_monotonic(): void
    {
        $this->assertSame($this->account->id * 1_000_000 + $this->account->credentials_version, $this->account->collectorVersion());
    }

    private function assertCreateUnknown(callable $call): void
    {
        try {
            $call();
            $this->fail('PortalOutcomeUnknown expected');
        } catch (PortalOutcomeUnknown $e) {
            $this->assertSame('555', $e->externalId);
        }
    }

    public function test_poll_failure_on_create_is_resolved_by_same_key(): void
    {
        // Поставили, опрос упал (504) — тот же ключ отдаёт ту же запись, уже done: публикация не повторяется.
        Http::fake([
            self::URL => Http::sequence()->push(self::row('sent'), 202)->push(self::row('done', ['http_status' => 200, 'json' => ['ok' => 1]])),
            self::URL.'/*' => Http::response('', 504),
        ]);

        $response = $this->gateway()->http('POST', 'PaidService/create-application', json: ['a' => 1], create: true, draftId: 555);

        $this->assertSame(200, $response->status);
        $this->assertSame(['p-1', 'p-1'], array_column($this->sent(), 'request_key'));
    }

    public function test_transport_failure_on_create_twice_is_outcome_unknown(): void
    {
        Http::fake([self::URL => Http::response('', 503)]);

        $this->assertCreateUnknown(fn () => $this->gateway()->http('POST', 'PaidService/create-application', json: [], create: true, draftId: 555));
    }

    public function test_create_still_sent_at_deadline_is_outcome_unknown(): void
    {
        $row = self::row('sent');
        $row['deadline_at'] = now()->subMinute()->toIso8601String();
        Http::fake([self::URL => Http::response($row, 202), self::URL.'/*' => Http::response($row, 202)]);

        $this->assertCreateUnknown(fn () => $this->gateway()->http('POST', 'PaidService/create-application', json: [], create: true, draftId: 555));
    }

    public function test_create_still_queued_at_deadline_is_offline_once_the_site_closes_it(): void
    {
        $row = self::row('queued');
        $row['deadline_at'] = now()->subMinute()->toIso8601String();
        // Сайт закрывает просроченные «по опросу»: последний GET подтверждает expired — на портал не уходило.
        Http::fake([
            self::URL => Http::response($row, 202),
            self::URL.'/*' => Http::response(self::row('expired', null, 'collector_offline')),
        ]);

        try {
            $this->gateway()->http('POST', 'PaidService/create-application', json: [], create: true, draftId: 555);
            $this->fail('no exception');
        } catch (PortalUnavailable $e) {
            $this->assertSame('gshome.portals.errors.collector_offline', $e->errorCode()['key'] ?? null);
        }
    }

    public function test_upload_401_runs_session_and_retries(): void
    {
        Http::fakeSequence(self::URL)
            ->push(self::row('done', ['http_status' => 401]))
            ->push(self::row('done', ['ok' => true, 'login' => 'agent@ss.ge']))
            ->push(self::row('done', ['http_status' => 200, 'json' => ['imageUrl' => 'x']]));

        $this->assertSame(200, $this->gateway()->upload('https://p.test/a.jpg', 7)->status);
        $this->assertSame(['upload_from_url', 'session', 'upload_from_url'], array_column($this->sent(), 'op'));
    }

    public function test_every_gateway_error_key_has_text_in_all_locales(): void
    {
        $source = (string) file_get_contents(app_path('Portals/SsGe/CollectorSsGeGateway.php'));
        preg_match_all("/keyed\\([A-Za-z]+::class, '([a-z_]+)'\\)/", $source, $m);
        $this->assertNotEmpty($m[1]);
        foreach (['ru', 'en', 'ka'] as $locale) {
            foreach (array_unique([...$m[1], 'collector_lost_create', 'collector_request_refused']) as $code) {
                $this->assertNotSame('gshome.portals.errors.'.$code, __('gshome.portals.errors.'.$code, ['portal' => 'ss.ge'], $locale), "$locale: $code");
            }
        }
    }

    public function test_login_mismatch_with_unreadable_password_is_auth_failed(): void
    {
        DB::table('portal_accounts')->where('id', $this->account->id)->update(['password' => 'not-encrypted']);
        $this->account->refresh();
        Http::fake([self::URL => Http::response(self::row('failed', null, 'login_mismatch'))]);

        $this->expectException(PortalAuthFailed::class);
        $this->gateway()->http('GET', 'RealEstate/get-draft');
    }

    public function test_create_still_queued_after_final_poll_is_outcome_unknown(): void
    {
        // Сборщик может взять запрос в ту же минуту — «не на связи» сказать нельзя, повторная публикация платная.
        $row = self::row('queued');
        $row['deadline_at'] = now()->subMinute()->toIso8601String();
        Http::fake([self::URL => Http::response($row, 202), self::URL.'/*' => Http::response($row, 202)]);

        $this->assertCreateUnknown(fn () => $this->gateway()->http('POST', 'PaidService/create-application', json: [], create: true, draftId: 555));
    }

    public function test_429_on_posting_create_is_not_queued(): void
    {
        Http::fake([self::URL => Http::response(['error' => ['code' => 'too_many_requests', 'message' => '']], 429)]);

        try {
            $this->gateway()->http('POST', 'PaidService/create-application', json: [], create: true, draftId: 555);
            $this->fail('no exception');
        } catch (PortalUnavailable $e) {
            $this->assertSame('gshome.portals.errors.collector_api_unavailable', $e->errorCode()['key'] ?? null);
        }
        $this->assertCount(1, $this->sent()); // без повтора: сайт отказал до постановки
    }

    public function test_429_while_polling_create_is_resolved_by_same_key(): void
    {
        Http::fake([
            self::URL => Http::sequence()->push(self::row('sent'), 202)->push(self::row('done', ['http_status' => 200, 'json' => ['ok' => 1]])),
            self::URL.'/*' => Http::response(['error' => ['code' => 'too_many_requests', 'message' => '']], 429),
        ]);

        $this->assertSame(200, $this->gateway()->http('POST', 'PaidService/create-application', json: [], create: true, draftId: 555)->status);
    }
}
