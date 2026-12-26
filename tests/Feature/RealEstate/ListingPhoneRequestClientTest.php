<?php

namespace Tests\Feature\RealEstate;

use App\RealEstate\Exceptions\RealEstatePhoneCooldown;
use App\RealEstate\Exceptions\RealEstatePhoneNotFound;
use App\RealEstate\RealEstateClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\RealEstateFake;
use Tests\TestCase;

class ListingPhoneRequestClientTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        RealEstateFake::configure();
    }

    public function test_start_posts_once_with_lang_and_parses(): void
    {
        RealEstateFake::fake(phonePosts: [Http::response(['data' => [
            'id' => '9f3c2a1e-7b4d-4c55-9a0e-1d2f3a4b5c6d', 'status' => 'queued',
            'eta_seconds' => 25, 'poll_after_ms' => 2000, 'deadline_at' => '2026-12-26T21:10:00+04:00',
            'error' => null, 'listing' => null,
        ]], 202)]);

        $r = app(RealEstateClient::class)->startPhoneRequest(13);

        $this->assertSame('queued', $r?->status);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $q): bool => $q->method() === 'POST' && str_ends_with($q->url(), '/listings/13/phone?lang='.app()->getLocale()));
    }

    public function test_start_cooldown_carries_retry_after(): void
    {
        RealEstateFake::fake(phonePosts: [Http::response(['error' => ['code' => 'phone_cooldown']], 429, ['Retry-After' => '120'])]);

        try {
            app(RealEstateClient::class)->startPhoneRequest(13);
            $this->fail('нужен RealEstatePhoneCooldown');
        } catch (RealEstatePhoneCooldown $e) {
            $this->assertSame(120, $e->retryAfter);
        }
    }

    public function test_state_404_is_phone_not_found(): void
    {
        RealEstateFake::fake(phoneGets: [Http::response(['error' => ['code' => 'not_found']], 404)]);

        $this->expectException(RealEstatePhoneNotFound::class);
        app(RealEstateClient::class)->phoneRequestState('abc');
    }
}
