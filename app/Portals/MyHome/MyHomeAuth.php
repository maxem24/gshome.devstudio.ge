<?php

namespace App\Portals\MyHome;

use App\Portals\Exceptions\PortalAuthFailed;
use App\Portals\Exceptions\PortalUnavailable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Вход на MyHome и кеш токена. access_token живёт 660 с, кешируем на 540: запас на часы и сеть.
 * Логин и пароль — только из config('services.myhome'); в сообщения исключений они не попадают.
 */
class MyHomeAuth
{
    /** Cloudflare отвечает 403/1010 на User-Agent по умолчанию. */
    public const USER_AGENT = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36';

    public const CACHE_KEY = 'portals:myhome:token';

    private const TOKEN_TTL = 540;

    private const LOGIN_URL = 'https://accounts.tnet.ge/api/ka/user/auth';

    /** Сколько ждать чужой вход, секунд. */
    private const LOCK_WAIT = 15;

    public function token(): string
    {
        $token = Cache::get(self::CACHE_KEY);
        if (is_string($token) && $token !== '') {
            return $token;
        }

        // Замок: параллельные джобы не должны входить одновременно — каждый вход выдаёт новый токен.
        // Вход — один запрос, его предел — timeout() (Guzzle считает в него и соединение); замок живёт
        // на 15 с дольше, чтобы не истечь посреди входа и не впустить второй процесс.
        try {
            return Cache::lock(self::CACHE_KEY.':lock', (int) ceil($this->timeout()) + 15)->block(self::LOCK_WAIT, function (): string {
                $cached = Cache::get(self::CACHE_KEY);
                if (is_string($cached) && $cached !== '') {
                    return $cached;
                }
                $token = $this->login();
                Cache::put(self::CACHE_KEY, $token, self::TOKEN_TTL);

                return $token;
            });
        } catch (LockTimeoutException) {
            throw new PortalUnavailable('MyHome: другой процесс входит дольше '.self::LOCK_WAIT.' с — повторите позже.');
        }
    }

    /** Токен отвергнут сервером — забыть, чтобы следующий вызов вошёл заново. */
    public function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    private function login(): string
    {
        $username = config('services.myhome.username');
        $password = config('services.myhome.password');
        if (! is_string($username) || $username === '' || ! is_string($password) || $password === '') {
            throw new PortalAuthFailed('MyHome: не заданы MYHOME_USERNAME / MYHOME_PASSWORD.');
        }

        try {
            $response = Http::withUserAgent(self::USER_AGENT)
                ->withHeaders(['Origin' => 'https://auth.tnet.ge', 'Referer' => 'https://auth.tnet.ge/'])
                ->acceptJson()->asJson()
                ->connectTimeout(5)->timeout($this->timeout())
                // Поле token — ответ reCAPTCHA; пустое сейчас принимается (docs/GSHome/14).
                ->post(self::LOGIN_URL, ['Email' => $username, 'Password' => $password, 'token' => '', 'Continue' => 'https://www.myhome.ge/']);
        } catch (ConnectionException) {
            throw new PortalUnavailable('MyHome: нет связи со страницей входа.');
        }

        if ($response->status() === 403 && str_contains($response->body(), '1010')) {
            throw new PortalUnavailable('MyHome: Cloudflare заблокировал запрос входа (1010).');
        }
        if ($response->serverError()) {
            throw new PortalUnavailable("MyHome: страница входа ответила {$response->status()}.");
        }
        $token = $response->successful() ? $response->json('data.access_token') : null;
        if (! is_string($token) || $token === '') {
            throw new PortalAuthFailed("MyHome: вход не удался (HTTP {$response->status()}).");
        }

        return $token;
    }

    private function timeout(): float
    {
        return (float) config('services.myhome.timeout', 30);
    }
}
