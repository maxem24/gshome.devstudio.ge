<?php

namespace Tests\Feature\Portals;

use App\Portals\Exceptions\PortalRejected;
use App\Portals\PhotoFetcher;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\ConnectionException;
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

    public function test_fetch_jpeg_reencodes_image_and_keeps_undecodable_body(): void
    {
        $image = imagecreatetruecolor(4, 4);
        ob_start();
        imagewebp($image);
        $webp = (string) ob_get_clean();
        Http::fake([
            'a.example.test/*' => Http::response($webp, 200, ['Content-Type' => 'image/webp']),
            'b.example.test/*' => Http::response('IMG', 200, ['Content-Type' => 'image/webp']),
        ]);

        $jpeg = $this->fetcher()->fetchJpeg('https://a.example.test/x.webp');
        $this->assertStringStartsWith("\xFF\xD8", $jpeg);
        $this->assertSame('IMG', $this->fetcher()->fetchJpeg('https://b.example.test/x.webp'));

        // Заголовок PNG на 10000×10000 (100 Мп) — не декодируется, отдаётся как есть.
        $huge = "\x89PNG\r\n\x1a\n\x00\x00\x00\x0dIHDR".pack('NN', 10000, 10000)."\x08\x02\x00\x00\x00";
        Http::fake(['c.example.test/*' => Http::response($huge, 200, ['Content-Type' => 'image/png'])]);
        $this->assertSame($huge, $this->fetcher()->fetchJpeg('https://c.example.test/x.png'));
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

    public function test_request_options_pin_the_checked_ip_and_never_stream(): void
    {
        $flag = false;
        $v4 = $this->fetcher()->requestOptions('photos.example.test', '93.184.216.34', $flag);
        $v6 = $this->fetcher()->requestOptions('photos.example.test', '2606:2800:220:1::1', $flag);
        $literal = $this->fetcher()->requestOptions('93.184.216.34', null, $flag);

        // stream => true уводит запрос в StreamHandler, а тот бросает InvalidArgumentException на опции curl
        // и не закрепляет IP (vendor/guzzlehttp/guzzle/src/Handler/StreamHandler.php, rejectUnsupportedRequestOptions).
        foreach ([$v4, $v6, $literal] as $options) {
            $this->assertArrayNotHasKey('stream', $options);
            $this->assertSame('', $options['proxy']);
            $this->assertFalse($options['decode_content']);
            $this->assertFalse($options['allow_redirects']);
            $this->assertSame(['https'], $options['protocols']);
            $this->assertSame(5, $options['connect_timeout']);
            $this->assertSame(30, $options['timeout']);
            $this->assertIsCallable($options['progress']);
            $this->assertIsCallable($options['on_headers']);
        }
        // Guzzle 8 разрешает в curl только свой список опций; кроме CURLOPT_RESOLVE там ничего быть не должно.
        $this->assertSame([CURLOPT_RESOLVE => ['photos.example.test:443:93.184.216.34']], $v4['curl']);
        $this->assertSame([CURLOPT_RESOLVE => ['photos.example.test:443:[2606:2800:220:1::1]']], $v6['curl']);
        $this->assertArrayNotHasKey('curl', $literal);
    }

    public function test_progress_callback_aborts_only_past_the_cap(): void
    {
        $flag = false;
        $abort = PhotoFetcher::abortOverCap($flag);

        $this->assertFalse($abort(0, 1000, 0, 0));
        $this->assertFalse($abort(0, PhotoFetcher::MAX_BYTES, 0, 0));
        $this->assertFalse($flag);
        $this->assertTrue($abort(0, PhotoFetcher::MAX_BYTES + 1, 0, 0));
        $this->assertSame(true, $flag); // колбэк меняет флаг по ссылке; assertTrue анализатор считает невозможным
    }

    public function test_on_headers_rejects_declared_oversize_and_sets_flag(): void
    {
        $flag = false;
        $onHeaders = $this->fetcher()->requestOptions('photos.example.test', '93.184.216.34', $flag)['on_headers'];

        $onHeaders(new Response(200, ['Content-Length' => (string) PhotoFetcher::MAX_BYTES]));
        $this->assertFalse($flag);
        try {
            $onHeaders(new Response(200, ['Content-Length' => (string) (PhotoFetcher::MAX_BYTES + 1)]));
            $this->fail('exception expected');
        } catch (\RuntimeException) {
            $this->assertSame(true, $flag); // флаг выставлен по ссылке из on_headers
        }
    }

    /**
     * Регресс: запрос проходит через настоящий стек Guzzle (не Http::fake) без InvalidArgumentException,
     * и curl берёт адрес из CURLOPT_RESOLVE. Сеть не нужна: .invalid не разрешается DNS, без закрепления
     * была бы ошибка резолва (cURL error 6), с ним — отказ соединения на 127.0.0.1:443.
     */
    public function test_real_handler_accepts_options_and_uses_the_pinned_ip(): void
    {
        Http::allowStrayRequests();
        $flag = false;
        try {
            $this->fetcher()->request('photo.invalid', '127.0.0.1', $flag)->get('https://photo.invalid/a.jpg');
            $this->fail('connection error expected');
        } catch (ConnectionException $e) {
            $this->assertStringNotContainsString('resolve', strtolower($e->getMessage()));
            $this->assertStringContainsString('cURL error 7', $e->getMessage()); // соединение с закреплённым 127.0.0.1
        }
        $this->assertFalse($flag);
    }

    /** Регресс: curl обрывает настоящую загрузку без Content-Length, как только скачано больше предела. */
    public function test_real_transfer_is_aborted_by_curl_past_the_cap(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($server);
        $port = (int) substr((string) stream_socket_get_name($server, false), strlen('127.0.0.1:'));
        fclose($server);
        $router = tempnam(sys_get_temp_dir(), 'photo-router');
        $done = $router.'.done';
        // 25 МБ кусками, без Content-Length; файл done появится, только если сервер отдал всё.
        file_put_contents($router, '<?php header("Content-Type: image/jpeg"); $c = str_repeat("x", 65536); for ($i = 0; $i < 400; $i++) { echo $c; flush(); } file_put_contents('.var_export($done, true).', "1");');
        $process = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", $router], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        $this->assertIsResource($process);

        try {
            $ready = false;
            for ($i = 0; $i < 50 && ! $ready; $i++) {
                $socket = @fsockopen('127.0.0.1', $port);
                $ready = $socket !== false;
                $ready ? fclose($socket) : usleep(100000);
            }
            $this->assertTrue($ready, 'php -S did not start');

            Http::allowStrayRequests();
            $flag = false;
            $thrown = null;
            try {
                // Те же опции, что у боевого запроса; только протокол http — у тестового сервера нет TLS.
                $this->fetcher()->request('127.0.0.1', null, $flag)->withOptions(['protocols' => ['http']])->get("http://127.0.0.1:{$port}/");
            } catch (\Throwable $e) {
                $thrown = $e;
            }
            $this->assertNotNull($thrown, 'abort expected');
            $this->assertStringContainsString('aborted by the progress callback', $thrown->getMessage());
            $this->assertTrue($flag);
            usleep(200000);
            $this->assertFileDoesNotExist($done);
        } finally {
            proc_terminate($process);
            proc_close($process);
            @unlink($router);
            @unlink($done);
        }
    }
}
