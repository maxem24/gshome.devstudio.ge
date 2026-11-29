<?php

namespace Tests\Feature\Portals;

use App\Portals\Exceptions\PortalRejected;
use App\Portals\PhotoFetcher;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PhotoFetcherTest extends TestCase
{
    private function fetcher(array $ips = ['93.184.216.34']): PhotoFetcher
    {
        return new PhotoFetcher(fn () => $ips);
    }

    public function test_happy_path_returns_body(): void
    {
        Http::fake(['photos.example.test/*' => Http::response('IMG', 200, ['Content-Type' => 'image/webp'])]);

        $this->assertSame('IMG', $this->fetcher()->fetch('https://photos.example.test/a.webp'));
        Http::assertSentCount(1);
    }

    public function test_http_is_rejected_without_request(): void
    {
        Http::fake();
        $this->expectException(PortalRejected::class);
        try {
            $this->fetcher()->fetch('http://photos.example.test/a.jpg');
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_literal_private_hosts_are_rejected_without_request(): void
    {
        Http::fake();
        foreach (['https://10.0.0.5/x.jpg', 'https://127.0.0.1/x.jpg', 'https://169.254.169.254/x.jpg', 'https://[::1]/x.jpg', 'https://[fc00::1]/x.jpg', 'https://[fe80::1]/x.jpg', 'https://[::ffff:127.0.0.1]/x.jpg', 'https://192.168.1.1/x.jpg'] as $url) {
            try {
                $this->fetcher()->fetch($url);
                $this->fail("rejected expected: {$url}");
            } catch (PortalRejected $e) {
                $this->assertStringNotContainsString('x.jpg', $e->getMessage());
            }
        }
        Http::assertNothingSent();
    }

    public function test_host_resolving_to_private_ip_is_rejected(): void
    {
        Http::fake();
        $this->expectException(PortalRejected::class);
        try {
            $this->fetcher(['93.184.216.34', '10.1.2.3'])->fetch('https://evil.example.test/a.jpg');
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_redirect_is_not_followed(): void
    {
        Http::fake(['photos.example.test/*' => Http::response('', 302, ['Location' => 'https://10.0.0.5/'])]);
        $this->expectException(PortalRejected::class);
        try {
            $this->fetcher()->fetch('https://photos.example.test/a.jpg');
        } finally {
            Http::assertSentCount(1);
        }
    }

    public function test_non_image_content_type_is_rejected(): void
    {
        Http::fake(['photos.example.test/*' => Http::response('<html>', 200, ['Content-Type' => 'text/html'])]);
        $this->expectException(PortalRejected::class);
        $this->fetcher()->fetch('https://photos.example.test/a.jpg');
    }

    public function test_oversize_by_content_length_and_by_body_is_rejected(): void
    {
        Http::fake(['a.example.test/*' => Http::response('x', 200, ['Content-Type' => 'image/jpeg', 'Content-Length' => (string) (PhotoFetcher::MAX_BYTES + 1)]),
            'b.example.test/*' => Http::response(str_repeat('x', PhotoFetcher::MAX_BYTES + 1), 200, ['Content-Type' => 'image/jpeg'])]);
        foreach (['https://a.example.test/1.jpg', 'https://b.example.test/1.jpg'] as $url) {
            try {
                $this->fetcher()->fetch($url);
                $this->fail("rejected expected: {$url}");
            } catch (PortalRejected) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
