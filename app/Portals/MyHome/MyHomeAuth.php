<?php

namespace App\Portals\MyHome;

use App\Portals\AccountCredentials;
use App\Portals\Exceptions\PortalAuthFailed;
use App\Portals\Exceptions\PortalUnavailable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Вход на MyHome и кеш токена. access_token живёт 660 с, кешируем на 540: запас на часы и сеть.
 * Логин и пароль — из PortalAccount агента; в сообщения исключений они не попадают.
 */
class MyHomeAuth
{
    use AccountCredentials;

    /** Cloudflare отвечает 403/1010 на User-Agent по умолчанию. */
    public const USER_AGENT = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36';

    private const TOKEN_TTL = 540;

    private const LOGIN_URL = 'https://accounts.tnet.ge/api/ka/user/auth';

    /** Сколько ждать чужой вход, секунд. */
    private const LOCK_WAIT = 15;

    public function token(): string
    {
        $token = Cache::get($this->cacheKey());
        if (is_string($token) && $token !== '') {
            return $token;
        }

        // Замок: параллельные джобы не должны входить одновременно — каждый вход выдаёт новый токен.
        // Вход — один запрос, его предел — timeout() (Guzzle считает в него и соединение); замок живёт
        // на 15 с дольше, чтобы не истечь посреди входа и не впустить второй процесс.
        try {
            return Cache::lock($this->cacheKey().':lock', (int) ceil($this->timeout()) + 15)->block(self::LOCK_WAIT, function (): string {
                $cached = Cache::get($this->cacheKey());
                if (is_string($cached) && $cached !== '') {
                    return $cached;
                }
                $token = $this->login();
                Cache::put($this->cacheKey(), $token, self::TOKEN_TTL);

                return $token;
            });
        } catch (LockTimeoutException) {
            throw (new PortalUnavailable('MyHome: другой процесс входит дольше '.self::LOCK_WAIT.' с — повторите позже.'))
                ->withKey('gshome.portals.errors.login_busy', ['portal' => 'MyHome']);
        }
    }

    /** Токен отвергнут сервером — забыть, чтобы следующий вызов вошёл заново. */
    public function forget(): void
    {
        Cache::forget($this->cacheKey());
    }

    private function login(): string
    {
        [$username, $password] = $this->credentials('MyHome');

        try {
            $response = Http::withUserAgent(self::USER_AGENT)
                ->withHeaders(['Origin' => 'https://auth.tnet.ge', 'Referer' => 'https://auth.tnet.ge/'])
                ->acceptJson()->asJson()
                ->connectTimeout(5)->timeout($this->timeout())
                // Поле token — ответ reCAPTCHA; пустое сейчас принимается (docs/GSHome/14).
                ->post(self::LOGIN_URL, ['Email' => $username, 'Password' => $password, 'token' => '', 'Continue' => 'https://www.myhome.ge/']);
        } catch (ConnectionException) {
            throw (new PortalUnavailable('MyHome: нет связи со страницей входа.'))
                ->withKey('gshome.portals.errors.no_connection', ['portal' => 'MyHome']);
        }

        if ($response->status() === 403 && str_contains($response->body(), '1010')) {
            throw (new PortalUnavailable('MyHome: Cloudflare заблокировал запрос входа (1010).'))
                ->withKey('gshome.portals.errors.blocked', ['portal' => 'MyHome']);
        }
        if ($response->serverError()) {
            throw (new PortalUnavailable("MyHome: страница входа ответила {$response->status()}."))
                ->withKey('gshome.portals.errors.status', ['portal' => 'MyHome', 'status' => $response->status()]);
        }
        $token = $response->successful() ? $response->json('data.access_token') : null;
        if (! is_string($token) || $token === '') {
            throw (new PortalAuthFailed("MyHome: вход не удался (HTTP {$response->status()})."))
                ->withKey('gshome.portals.errors.login_failed', ['portal' => 'MyHome']);
        }

        return $token;
    }

    private function timeout(): float
    {
        return (float) config('services.myhome.timeout', 30);
    }
}
