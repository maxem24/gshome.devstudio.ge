<?php

namespace Tests\Feature\Portals;

use App\Portals\Exceptions\PortalRejected;
use App\Portals\PhotoFetcher;
use GuzzleHttp\Psr7\PumpStream;
use GuzzleHttp\Psr7\Utils;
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
        foreach (['https://10.0.0.5/x.jpg', 'https://127.0.0.1/x.jpg', 'https://169.254.169.254/x.jpg', 'https://[::1]/x.jpg', 'https://[fc00::1]/x.jpg', 'https://[fe80::1]/x.jpg', 'https://[::ffff:127.0.0.1]/x.jpg', 'https://192.168.1.1/x.jpg',
            'https://[::127.0.0.1]/x.jpg', 'https://[64:ff9b::7f00:1]/x.jpg', 'https://[64:ff9b::a00:1]/x.jpg', 'https://[64:ff9b:1::7f00:1]/x.jpg',
            'https://[2002:7f00:1::]/x.jpg', 'https://[2002:0a00:0001::1]/x.jpg', 'https://[2001:0:4136:e378::1]/x.jpg', 'https://[ff02::1]/x.jpg',
            'https://224.0.0.1/x.jpg', 'https://255.255.255.255/x.jpg', 'https://240.0.0.1/x.jpg', 'https://192.0.0.8/x.jpg', 'https://198.18.0.1/x.jpg', 'https://198.19.255.1/x.jpg'] as $url) {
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

    public function test_public_addresses_embedded_in_ipv6_stay_allowed(): void
    {
        $this->assertTrue(PhotoFetcher::isPublicIp('93.184.216.34'));
        $this->assertTrue(PhotoFetcher::isPublicIp('64:ff9b::5db8:d822'));
        $this->assertTrue(PhotoFetcher::isPublicIp('2002:5db8:d822::1'));
        $this->assertTrue(PhotoFetcher::isPublicIp('2606:2800:220:1:248:1893:25c8:1946'));
    }

    public function test_trailing_dot_host_is_normalized_before_check_and_request(): void
    {
        Http::fake(['photos.example.test/*' => Http::response('IMG', 200, ['Content-Type' => 'image/jpeg'])]);
        $seen = [];
        $fetcher = new PhotoFetcher(function (string $host) use (&$seen) {
            $seen[] = $host;

            return ['93.184.216.34'];
        });

        $this->assertSame('IMG', $fetcher->fetch('https://Photos.Example.Test./a.jpg?x=1'));
        $this->assertSame(['photos.example.test'], $seen);
        Http::assertSent(fn ($r) => $r->url() === 'https://photos.example.test/a.jpg?x=1');
    }

    public function test_double_trailing_dot_is_rejected(): void
    {
        Http::fake();
        $this->expectException(PortalRejected::class);
        $this->fetcher()->fetch('https://photos.example.test../a.jpg');
    }

    public function test_non_443_port_and_userinfo_are_rejected(): void
    {
        Http::fake(['photos.example.test/*' => Http::response('IMG', 200, ['Content-Type' => 'image/png'])]);
        foreach (['https://photos.example.test:8443/a.jpg', 'https://photos.example.test:80/a.jpg', 'https://user:pw@photos.example.test/a.jpg'] as $url) {
            try {
                $this->fetcher()->fetch($url);
                $this->fail("rejected expected: {$url}");
            } catch (PortalRejected) {
                $this->addToAssertionCount(1);
            }
        }
        Http::assertNothingSent();
        $this->assertSame('IMG', $this->fetcher()->fetch('https://photos.example.test:443/a.png'));
    }

    public function test_read_capped_stops_pulling_past_the_cap(): void
    {
        $pulled = 0;
        $stream = new PumpStream(function (int $length) use (&$pulled): string {
            $pulled += $length;

            return str_repeat('x', $length);
        });

        try {
            $this->fetcher()->readCapped($stream, 'photos.example.test');
            $this->fail('rejected expected');
        } catch (PortalRejected $e) {
            $this->assertStringContainsString('photos.example.test', $e->getMessage());
        }
        $this->assertLessThanOrEqual(PhotoFetcher::MAX_BYTES + 2 * 65536, $pulled);
    }

    public function test_read_capped_returns_under_cap_stream_intact(): void
    {
        $data = random_bytes(200000);

        $this->assertSame($data, $this->fetcher()->readCapped(Utils::streamFor($data)));
        $this->assertSame(str_repeat('y', PhotoFetcher::MAX_BYTES), $this->fetcher()->readCapped(Utils::streamFor(str_repeat('y', PhotoFetcher::MAX_BYTES))));
    }

    public function test_compressed_response_is_rejected(): void
    {
        Http::fake(['photos.example.test/*' => Http::response(gzencode('IMG'), 200, ['Content-Type' => 'image/jpeg', 'Content-Encoding' => 'gzip'])]);
        $this->expectException(PortalRejected::class);
        $this->fetcher()->fetch('https://photos.example.test/a.jpg');
    }

    public function test_request_asks_for_identity_encoding(): void
    {
        Http::fake(['photos.example.test/*' => Http::response('IMG', 200, ['Content-Type' => 'image/jpeg', 'Content-Encoding' => 'identity'])]);
        $this->assertSame('IMG', $this->fetcher()->fetch('https://photos.example.test/a.jpg'));
        Http::assertSent(fn ($r) => $r->header('Accept-Encoding') === ['identity']);
    }

    public function test_nat64_local_use_prefix_is_rejected_outright(): void
    {
        $this->assertFalse(PhotoFetcher::isPublicIp('64:ff9b:1::5db8:d822'));
        $this->assertFalse(PhotoFetcher::isPublicIp('64:ff9b:1:abcd::1'));
    }
}
