<?php

namespace App\Portals;

use App\Portals\Exceptions\PortalRejected;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Безопасная загрузка фото по адресу из Real Estate (защита от SSRF): только https, без редиректов,
 * хост не должен разрешаться в частные, loopback, link-local и зарезервированные адреса, ответ — image/*,
 * не больше 15 МБ. В сообщениях об ошибках — только хост.
 */
class PhotoFetcher
{
    public const MAX_BYTES = 15 * 1024 * 1024;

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
        if ($host === '' || ($parts['scheme'] ?? '') !== 'https') {
            throw new PortalRejected('Фото: разрешён только https-адрес ('.($host ?: 'без хоста').').');
        }
        $ips = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : ($this->resolver)($host);
        if ($ips === []) {
            throw new PortalRejected("Фото: хост {$host} не разрешается.");
        }
        foreach ($ips as $ip) {
            if (! self::isPublicIp($ip)) {
                throw new PortalRejected("Фото: хост {$host} указывает на закрытый адрес.");
            }
        }

        $options = [];
        if (filter_var($host, FILTER_VALIDATE_IP) === false && defined('CURLOPT_RESOLVE')) {
            // Закрепляем проверенный IP: между проверкой и запросом DNS не должен ответить иначе.
            $port = (int) ($parts['port'] ?? 443);
            $options['curl'] = [CURLOPT_RESOLVE => ["{$host}:{$port}:{$ips[0]}"]];
        }

        try {
            $response = Http::withUserAgent(self::USER_AGENT)->withOptions($options)->withoutRedirecting()
                ->connectTimeout(5)->timeout(30)->get($url);
        } catch (ConnectionException) {
            throw new PortalRejected("Фото: хост {$host} не отвечает.");
        }

        if ($response->redirect()) {
            throw new PortalRejected("Фото: хост {$host} отвечает редиректом, он не выполняется.");
        }
        if (! $response->successful()) {
            throw new PortalRejected("Фото: хост {$host} ответил {$response->status()}.");
        }
        if (! str_starts_with(strtolower($response->header('Content-Type')), 'image/')) {
            throw new PortalRejected("Фото: хост {$host} отдал не изображение.");
        }
        $body = $response->body();
        if ($body === '') {
            throw new PortalRejected("Фото: хост {$host} отдал пустой файл.");
        }
        if ((int) $response->header('Content-Length') > self::MAX_BYTES || strlen($body) > self::MAX_BYTES) {
            throw new PortalRejected("Фото: файл с хоста {$host} больше 15 МБ.");
        }

        $mime = strtolower(trim(explode(';', $response->header('Content-Type'))[0]));

        return ['body' => $body, 'mime' => preg_match('~^image/[a-z0-9.+-]+$~', $mime) === 1 ? $mime : 'image/jpeg'];
    }

    public static function isPublicIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
        $packed = inet_pton($ip);
        if ($packed === false) {
            return false;
        }
        if (strlen($packed) === 4) {
            $a = ord($packed[0]);
            $b = ord($packed[1]);

            return ! ($a === 127 || $a === 0 || ($a === 169 && $b === 254) || ($a === 100 && $b >= 64 && $b <= 127));
        }
        // IPv6: ::1, ::, fc00::/7, fe80::/10 и IPv4, вложенный в ::ffff:a.b.c.d
        if ($packed === inet_pton('::1') || $packed === inet_pton('::')) {
            return false;
        }
        $first = ord($packed[0]);
        $second = ord($packed[1]);
        if (($first & 0xFE) === 0xFC || ($first === 0xFE && ($second & 0xC0) === 0x80)) {
            return false;
        }
        if (str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            return self::isPublicIp(inet_ntop(substr($packed, 12)) ?: '0.0.0.0');
        }

        return true;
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
