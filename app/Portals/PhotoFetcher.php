<?php

namespace App\Portals;

use App\Portals\Exceptions\PortalRejected;
use Closure;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\ResponseInterface;

/**
 * Безопасная загрузка фото по адресу из Real Estate (защита от SSRF): только https, без редиректов,
 * хост не должен разрешаться в частные, loopback, link-local и зарезервированные адреса, ответ — image/*,
 * не больше 15 МБ. В сообщениях об ошибках — только хост.
 */
class PhotoFetcher
{
    public const MAX_BYTES = 15 * 1024 * 1024;

    /** Больше 40 Мп не декодируем для перекодирования в JPEG (защита памяти воркера). */
    public const MAX_PIXELS = 40_000_000;

    private const USER_AGENT = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36';

    /** @var Closure(string): list<string> */
    private Closure $resolver;

    /** @param  (Closure(string): list<string>)|null  $resolver  host → список IP; в тестах подменяется */
    public function __construct(?Closure $resolver = null)
    {
        $this->resolver = $resolver ?? self::resolveDns(...);
    }

    /** @throws PortalRejected */
    public function fetch(string $url): string
    {
        return $this->fetchImage($url)['body'];
    }

    /**
     * То же, что fetch(), но перекодированное в JPEG (GD): WAF портала не видит исходные байты — Cloudflare MyHome
     * отклонял некоторые webp-файлы с 403. Не декодируется или больше MAX_PIXELS — исходный файл как есть.
     * Снятие EXIF здесь не гарантируется: фото берутся из уже опубликованных объявлений, это не задача метода.
     *
     * @throws PortalRejected
     */
    public function fetchJpeg(string $url): string
    {
        $body = $this->fetch($url);
        // Размеры — из заголовка файла, до декодирования: 15 МБ сжатого файла могут раскрыться в гигабайты пикселей.
        $size = @getimagesizefromstring($body);
        if ($size === false || $size[0] * $size[1] > self::MAX_PIXELS) {
            return $body;
        }
        $image = @imagecreatefromstring($body);
        if ($image === false) {
            return $body;
        }
        ob_start();
        $ok = imagejpeg($image, null, 88);
        $jpeg = (string) ob_get_clean();

        return $ok && $jpeg !== '' ? $jpeg : $body;
    }

    /**
     * То же, что fetch(), но с типом содержимого из ответа (image/jpeg, image/png, …).
     *
     * @return array{body: string, mime: string}
     *
     * @throws PortalRejected
     */
    public function fetchImage(string $url): array
    {
        $parts = parse_url($url);
        $host = is_array($parts) && isset($parts['host']) ? strtolower(trim($parts['host'], '[]')) : '';
        if ($host !== '' && str_ends_with($host, '.')) {
            $host = substr($host, 0, -1); // один хвостовой «.» — тот же хост; нормализуем до проверки и до запроса
        }
        if ($host === '' || str_ends_with($host, '.') || ($parts['scheme'] ?? '') !== 'https') {
            throw (new PortalRejected('Фото: разрешён только https-адрес ('.($host ?: 'без хоста').').'))
                ->withKey('gshome.portals.errors.photo_failed', ['host' => $host ?: '—']);
        }
        if (isset($parts['user']) || isset($parts['pass']) || (isset($parts['port']) && $parts['port'] !== 443)) {
            throw (new PortalRejected("Фото: хост {$host}: разрешён только порт 443 и адрес без логина."))
                ->withKey('gshome.portals.errors.photo_failed', ['host' => $host]);
        }
        $isIp = filter_var($host, FILTER_VALIDATE_IP) !== false;
        $ips = $isIp ? [$host] : ($this->resolver)($host);
        if ($ips === []) {
            throw (new PortalRejected("Фото: хост {$host} не разрешается."))
                ->withKey('gshome.portals.errors.photo_failed', ['host' => $host]);
        }
        foreach ($ips as $ip) {
            if (! self::isPublicIp($ip)) {
                throw (new PortalRejected("Фото: хост {$host} указывает на закрытый адрес."))
                    ->withKey('gshome.portals.errors.photo_failed', ['host' => $host]);
            }
        }

        // Закрепляем проверенный IP: между проверкой и запросом DNS не должен ответить иначе.
        $pinnedIp = $isIp ? null : $ips[0];
        // Запрашиваем нормализованный адрес, а не исходную строку.
        $target = 'https://'.($isIp && str_contains($host, ':') ? "[{$host}]" : $host).($parts['path'] ?? '/')
            .(isset($parts['query']) ? '?'.$parts['query'] : '');

        $tooBig = false;
        try {
            $response = $this->request($host, $pinnedIp, $tooBig)->get($target);
        } catch (\Throwable $e) {
            if ($tooBig) {
                throw (new PortalRejected("Фото: файл с хоста {$host} больше 15 МБ."))
                    ->withKey('gshome.portals.errors.photo_too_big', ['host' => $host]);
            }
            if ($e instanceof ConnectionException || $e instanceof GuzzleException) {
                throw (new PortalRejected("Фото: хост {$host} не отвечает."))
                    ->withKey('gshome.portals.errors.photo_failed', ['host' => $host]);
            }

            throw $e;
        }

        if ($response->redirect()) {
            throw (new PortalRejected("Фото: хост {$host} отвечает редиректом, он не выполняется."))
                ->withKey('gshome.portals.errors.photo_failed', ['host' => $host]);
        }
        if (! $response->successful()) {
            throw (new PortalRejected("Фото: хост {$host} ответил {$response->status()}."))
                ->withKey('gshome.portals.errors.photo_failed', ['host' => $host]);
        }
        if (! str_starts_with(strtolower($response->header('Content-Type')), 'image/')) {
            throw (new PortalRejected("Фото: хост {$host} отдал не изображение."))
                ->withKey('gshome.portals.errors.photo_failed', ['host' => $host]);
        }
        $encoding = strtolower(trim($response->header('Content-Encoding')));
        if ($encoding !== '' && $encoding !== 'identity') {
            throw (new PortalRejected("Фото: хост {$host} отдал сжатый ответ, он не принимается."))
                ->withKey('gshome.portals.errors.photo_failed', ['host' => $host]);
        }
        if ((int) $response->header('Content-Length') > self::MAX_BYTES) {
            throw (new PortalRejected("Фото: файл с хоста {$host} больше 15 МБ."))
                ->withKey('gshome.portals.errors.photo_too_big', ['host' => $host]);
        }
        $body = $response->body();
        if (strlen($body) > self::MAX_BYTES) { // запасная проверка: обрыв по ходу загрузки делает сам curl (progress)
            throw (new PortalRejected("Фото: файл с хоста {$host} больше 15 МБ."))
                ->withKey('gshome.portals.errors.photo_too_big', ['host' => $host]);
        }
        if ($body === '') {
            throw (new PortalRejected("Фото: хост {$host} отдал пустой файл."))
                ->withKey('gshome.portals.errors.photo_failed', ['host' => $host]);
        }

        $mime = strtolower(trim(explode(';', $response->header('Content-Type'))[0]));

        return ['body' => $body, 'mime' => preg_match('~^image/[a-z0-9.+-]+$~', $mime) === 1 ? $mime : 'image/jpeg'];
    }

    /**
     * Настроенный запрос к хосту фото. $tooBig выставляется, если загрузку оборвали из-за размера.
     *
     * @param-out bool $tooBig
     */
    public function request(string $host, ?string $pinnedIp, bool &$tooBig): PendingRequest
    {
        return Http::withUserAgent(self::USER_AGENT)->withHeaders(['Accept-Encoding' => 'identity'])
            ->withOptions($this->requestOptions($host, $pinnedIp, $tooBig));
    }

    /**
     * Опции Guzzle для загрузки фото.
     *
     * Без опции stream: с ней Guzzle отдаёт запрос StreamHandler, а тот отвергает опцию curl
     * (InvalidArgumentException) и не умеет закреплять IP. Размер ограничивает сам curl через progress:
     * Guzzle 8 не принимает CURLOPT_NOPROGRESS, CURLOPT_XFERINFOFUNCTION и CURLOPT_MAXFILESIZE_LARGE в опции curl.
     *
     * @param-out bool $tooBig
     *
     * @return array<string, mixed>
     */
    public function requestOptions(string $host, ?string $pinnedIp, bool &$tooBig): array
    {
        $options = [
            'proxy' => '', // прокси из окружения обошёл бы проверку адреса
            'allow_redirects' => false,
            'protocols' => ['https'],
            'connect_timeout' => 5,
            'timeout' => 30,
            // Без распаковки: иначе gzip-ответ «до 15 МБ» разворачивается в гигабайты.
            'decode_content' => false,
            // Content-Length больше предела — обрываем сразу, как пришли заголовки.
            'on_headers' => function (ResponseInterface $response) use (&$tooBig): void {
                if ((int) $response->getHeaderLine('Content-Length') > self::MAX_BYTES) {
                    $tooBig = true;
                    throw new \RuntimeException('too big');
                }
            },
            'progress' => self::abortOverCap($tooBig),
        ];
        if ($pinnedIp !== null) {
            $pinned = str_contains($pinnedIp, ':') ? "[{$pinnedIp}]" : $pinnedIp;
            $options['curl'] = [CURLOPT_RESOLVE => ["{$host}:443:{$pinned}"]];
        }

        return $options;
    }

    /**
     * Колбэк progress: истина обрывает передачу в curl, как только скачано больше MAX_BYTES.
     *
     * @param-out bool $tooBig
     *
     * @return Closure(int, int, int, int): bool
     */
    public static function abortOverCap(bool &$tooBig): Closure
    {
        return function (int $downloadTotal, int $downloaded, int $uploadTotal, int $uploaded) use (&$tooBig): bool {
            if ($downloaded > self::MAX_BYTES) {
                $tooBig = true;
            }

            return $tooBig;
        };
    }

    public static function isPublicIp(string $ip): bool
    {
        $packed = filter_var($ip, FILTER_VALIDATE_IP) !== false ? inet_pton($ip) : false;
        if ($packed === false) {
            return false;
        }
        if (strlen($packed) === 4) {
            return self::isPublicV4($packed);
        }
        $first = ord($packed[0]);
        $second = ord($packed[1]);
        if ($first === 0xFF // ff00::/8 multicast
            || ($first & 0xFE) === 0xFC // fc00::/7
            || ($first === 0xFE && ($second & 0xC0) === 0x80)) { // fe80::/10
            return false;
        }
        if (str_starts_with($packed, hex2bin('0064ff9b0001'))) { // 64:ff9b:1::/48: IPv4 не в последних 4 байтах (RFC 8215)
            return false;
        }
        $zeros10 = str_repeat("\0", 10);
        if (str_starts_with($packed, str_repeat("\0", 12))
            || str_starts_with($packed, $zeros10."\xff\xff") // ::ffff:a.b.c.d
            || str_starts_with($packed, hex2bin('0064ff9b').str_repeat("\0", 8))) { // 64:ff9b::/96 NAT64
            return self::isPublicV4(substr($packed, 12)); // :: и ::1 тоже сюда: 0.0.0.0 и 0.0.0.1 закрыты
        }
        if (str_starts_with($packed, "\x20\x02")) { // 2002::/16 6to4
            return self::isPublicV4(substr($packed, 2, 4));
        }
        if (str_starts_with($packed, "\x20\x01\x00\x00")) { // 2001::/32 Teredo
            return false;
        }

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    /** @param  string  $v4  4 байта */
    private static function isPublicV4(string $v4): bool
    {
        $a = ord($v4[0]);
        $b = ord($v4[1]);
        $c = ord($v4[2]);
        $closed = $a === 0 || $a === 10 || $a === 127 || $a >= 224 // multicast, reserved, broadcast
            || ($a === 100 && $b >= 64 && $b <= 127)
            || ($a === 169 && $b === 254)
            || ($a === 172 && $b >= 16 && $b <= 31)
            || ($a === 192 && $b === 168)
            || ($a === 192 && $b === 0 && $c === 0)
            || ($a === 198 && ($b === 18 || $b === 19));

        return ! $closed;
    }

    /** @return list<string> */
    private static function resolveDns(string $host): array
    {
        $ips = gethostbynamel($host) ?: [];
        foreach (dns_get_record($host, DNS_AAAA) ?: [] as $record) {
            if (isset($record['ipv6'])) {
                $ips[] = $record['ipv6'];
            }
        }

        return $ips;
    }
}
