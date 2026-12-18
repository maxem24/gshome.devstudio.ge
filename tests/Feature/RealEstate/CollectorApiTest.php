<?php

namespace Tests\Feature\RealEstate;

use App\Models\User;
use App\RealEstate\Collector\CollectorApi;
use App\RealEstate\Collector\CollectorApiException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\Support\RealEstateFake;
use Tests\TestCase;

class CollectorApiTest extends TestCase
{
    private const BASE = RealEstateFake::URL;

    protected function setUp(): void
    {
        parent::setUp();
        RealEstateFake::configure();
    }

    private function agent(int $id = 42, string $name = 'Ana'): User
    {
        $user = new User(['name' => $name]);
        $user->id = $id;

        return $user;
    }

    public function test_issue_code_posts_agent_ref_and_name_and_returns_code(): void
    {
        Http::fake([self::BASE.'/collector-bindings/codes' => Http::response(['code' => 'K7M2QX9P', 'expires_at' => '2026-12-18T12:10:00+00:00'], 201)]);

        $code = app(CollectorApi::class)->issueCode($this->agent());

        $this->assertSame('K7M2QX9P', $code['code']);
        $this->assertSame('2026-12-18T12:10:00+00:00', $code['expires_at']->toIso8601String());
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r->data() === ['agent_ref' => '42', 'agent_name' => 'Ana']
            && $r->hasHeader('Authorization', 'Bearer test-key'));
    }

    public function test_binding_unbound_and_bound(): void
    {
        Http::fakeSequence(self::BASE.'/collector-bindings/42')
            ->push(['bound' => false])
            ->push(['bound' => true, 'collector' => ['name' => 'MacBook Ани', 'online' => true, 'version' => '1.3.0', 'portals_ready' => true]]);
        $api = app(CollectorApi::class);

        $this->assertFalse($api->binding($this->agent())->bound);
        $bound = $api->binding($this->agent());
        $this->assertTrue($bound->bound);
        $this->assertTrue($bound->portalsReady);
        $this->assertSame('MacBook Ани', $bound->name);
        $this->assertSame('1.3.0', $bound->version);
    }

    public function test_unbind_sends_delete(): void
    {
        Http::fake([self::BASE.'/collector-bindings/42' => Http::response(null, 204)]);

        app(CollectorApi::class)->unbind($this->agent());

        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE');
    }

    public function test_put_and_clear_credentials(): void
    {
        Http::fake([self::BASE.'/collector-bindings/42/credentials' => Http::response(null, 204)]);
        $api = app(CollectorApi::class);

        $api->putCredentials(42, 'ssge', 'a@b.ge', 'pw', 7_000_002);
        $api->clearCredentials(42, 'myhome');

        Http::assertSentInOrder([
            fn (Request $r) => $r->method() === 'PUT' && $r->data() === ['portal' => 'ssge', 'login' => 'a@b.ge', 'password' => 'pw', 'version' => 7_000_002],
            fn (Request $r) => $r->method() === 'PUT' && $r->data() === ['portal' => 'myhome', 'clear' => true],
        ]);
    }

    public function test_submit_returns_done_from_long_poll(): void
    {
        Http::fake([self::BASE.'/portal-requests' => Http::response(['id' => 'u1', 'status' => 'done', 'deadline_at' => now()->addMinute()->toIso8601String(), 'result' => ['http_status' => 200, 'json' => ['a' => 1]]])]);

        $result = app(CollectorApi::class)->submit(['op' => 'session']);

        $this->assertSame('done', $result->status);
        $this->assertTrue($result->isFinal());
        $this->assertSame(200, $result->result['http_status']);
        Http::assertSentCount(1);
    }

    public function test_submit_polls_get_with_wait_after_202(): void
    {
        $deadline = now()->addMinutes(2)->toIso8601String();
        Http::fake([
            self::BASE.'/portal-requests' => Http::response(['id' => 'u1', 'status' => 'queued', 'deadline_at' => $deadline], 202),
            self::BASE.'/portal-requests/u1*' => Http::sequence()
                ->push(['id' => 'u1', 'status' => 'leased', 'deadline_at' => $deadline], 202)
                ->push(['id' => 'u1', 'status' => 'done', 'deadline_at' => $deadline, 'result' => ['http_status' => 200]]),
        ]);

        $result = app(CollectorApi::class)->submit(['op' => 'session']);

        $this->assertSame('done', $result->status);
        $gets = Http::recorded(fn (Request $r) => $r->method() === 'GET')->values();
        $this->assertCount(2, $gets);
        $this->assertStringContainsString('wait=50', $gets[0][0]->url());
    }

    public function test_submit_stops_after_deadline_and_returns_last_status(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-18T12:00:00+00:00'));
        Http::fake([
            self::BASE.'/portal-requests' => Http::response(['id' => 'u1', 'status' => 'queued', 'deadline_at' => '2026-12-18T11:00:00+00:00'], 202),
            self::BASE.'/portal-requests/u1*' => Http::response(['id' => 'u1', 'status' => 'queued', 'deadline_at' => '2026-12-18T11:00:00+00:00'], 202),
        ]);

        $result = app(CollectorApi::class)->submit(['op' => 'session']);

        $this->assertSame('queued', $result->status);
        $this->assertFalse($result->isFinal());
        $this->assertLessThanOrEqual(2, count(Http::recorded()));
    }

    public function test_submit_409_collector_too_old_throws_with_code(): void
    {
        Http::fake([self::BASE.'/portal-requests' => Http::response(['error' => ['code' => 'collector_too_old', 'message' => 'old']], 409)]);

        try {
            app(CollectorApi::class)->submit(['op' => 'session']);
            $this->fail('no exception');
        } catch (CollectorApiException $e) {
            $this->assertSame('collector_too_old', $e->errorCode);
            $this->assertSame(409, $e->httpStatus);
        }
    }

    public function test_password_never_in_exception_message(): void
    {
        Http::fake([self::BASE.'/collector-bindings/42/credentials' => Http::response(['error' => ['code' => 'invalid_credentials', 'message' => 'bad s3cr3t']], 422)]);

        try {
            app(CollectorApi::class)->putCredentials(42, 'ssge', 'a@b.ge', 's3cr3t', 1);
            $this->fail('no exception');
        } catch (CollectorApiException $e) {
            $this->assertSame('invalid_credentials', $e->errorCode);
            $this->assertStringNotContainsString('s3cr3t', $e->getMessage());
        }
    }
}
