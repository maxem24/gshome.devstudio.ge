<?php

namespace App\Portals\SsGe;

use App\Portals\Exceptions\PortalAuthFailed;
use App\Portals\Exceptions\PortalUnavailable;
use Carbon\CarbonImmutable;
use DOMDocument;
use DOMElement;
use DOMXPath;
use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Вход на ss.ge: пять запросов сайта (docs/GSHome/15, «Схема 2»), токен — кеш на 55 минут (JWT живёт 60).
 * Куки между запросами — один CookieJar на вход; редиректы идём вручную, чтобы видеть адрес страницы входа
 * (из него берётся returnUrl). Логин и пароль — только из config('services.ssge'); в сообщения исключений
 * они не попадают, тела ответов тоже.
 */
class SsGeAuth
{
    /** Cloudflare отвечает 403/1010 на User-Agent по умолчанию. */
    public const USER_AGENT = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36';

    public const CACHE_KEY = 'portals:ssge:token';

    private const TOKEN_TTL = 3300;

    private const HOME = 'https://home.ss.ge';

    private const ACCOUNT = 'https://account.ss.ge';

    private const MAX_HOPS = 10;

    /**
     * Предел всего входа, секунд. Без него худший случай — 25 запросов (csrf, signin + 10 редиректов, форма,
     * callback + 10 редиректов, session) × таймаут 30 с = 750 с. Каждый запрос получает таймаут не больше
     * остатка предела, поэтому вход заканчивается не позже LOGIN_BUDGET (+ доли секунды на разбор ответа).
     */
    public const LOGIN_BUDGET = 90;

    /** Замок дольше предела входа с запасом 30 с: не истечёт посреди входа и не впустит второй процесс. */
    private const LOCK_TTL = self::LOGIN_BUDGET + 30;

    /** Сколько ждать чужой вход, секунд. */
    private const LOCK_WAIT = 30;

    /** Когда истекает предел текущего входа. */
    private ?CarbonImmutable $deadline = null;

    public function token(): string
    {
        $token = Cache::get(self::CACHE_KEY);
        if (is_string($token) && $token !== '') {
            return $token;
        }

        // Замок: параллельные джобы не должны входить одновременно.
        try {
            return Cache::lock(self::CACHE_KEY.':lock', self::LOCK_TTL)->block(self::LOCK_WAIT, function (): string {
                $cached = Cache::get(self::CACHE_KEY);
                if (is_string($cached) && $cached !== '') {
                    return $cached;
                }
                $token = $this->login();
                Cache::put(self::CACHE_KEY, $token, self::TOKEN_TTL);

                return $token;
            });
        } catch (LockTimeoutException) {
            throw new PortalUnavailable('ss.ge: другой процесс входит дольше '.self::LOCK_WAIT.' с — повторите позже.');
        }
    }

    /** Токен отвергнут сервером — забыть, чтобы следующий вызов вошёл заново. */
    public function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    private function login(): string
    {
        $username = config('services.ssge.username');
        $password = config('services.ssge.password');
        if (! is_string($username) || $username === '' || ! is_string($password) || $password === '') {
            throw new PortalAuthFailed('ss.ge: не заданы SS_USERNAME / SS_PASSWORD.');
        }

        $jar = new CookieJar;
        $this->deadline = CarbonImmutable::now()->addSeconds(self::LOGIN_BUDGET);

        try {
            // 1. csrf
            $csrf = $this->guard($this->http($jar)->acceptJson()->get(self::HOME.'/api/auth/csrf'));
            $csrfToken = $csrf->json('csrfToken');
            if (! is_string($csrfToken) || $csrfToken === '') {
                throw new PortalAuthFailed('ss.ge: /api/auth/csrf не вернул csrfToken — вход на сайте изменился.');
            }

            // 2. signin → редиректы до страницы входа
            $signin = $this->http($jar)->asForm()->post(self::HOME.'/api/auth/signin/identity-server4', [
                'csrfToken' => $csrfToken, 'callbackUrl' => self::HOME.'/ka', 'json' => 'false',
            ]);
            [$page, $pageUrl] = $this->follow($jar, $this->guard($signin), self::HOME.'/api/auth/signin/identity-server4');

            // 3. форма входа
            $returnUrl = $this->returnUrlFrom($pageUrl);
            $form = $this->loginForm($page->body());
            $this->assertHost($form['action'], true); // пароль уходит только на account.ss.ge
            $fields = $form['hidden'];
            $fields['returnUrl'] = $returnUrl; // настоящее значение, а не шаблон ${returnUrl}
            $fields['userName'] = $username;
            $fields['password'] = $password;

            $ajax = $this->guard($this->http($jar)->asForm()->acceptJson()
                ->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Origin' => self::ACCOUNT, 'Referer' => $pageUrl])
                ->post($form['action'], $fields));
            $redirect = $ajax->successful() ? $ajax->json('redirectUrl') : null;
            if (! is_string($redirect) || $redirect === '') {
                throw new PortalAuthFailed("ss.ge: вход не удался (HTTP {$ajax->status()}): логин или пароль не приняты либо ss.ge включил проверку (SMS, TOTP, капча).");
            }

            // 4. redirectUrl → callback → главная
            $redirectUrl = $this->absolute($redirect, self::ACCOUNT);
            $this->assertHost($redirectUrl);
            $callback = $this->http($jar)->get($redirectUrl);
            $this->follow($jar, $this->guard($callback), $redirectUrl);

            // 5. сессия
            $session = $this->guard($this->http($jar)->acceptJson()->get(self::HOME.'/api/auth/session'));
        } catch (ConnectionException) {
            throw new PortalUnavailable('ss.ge: нет связи со страницей входа.');
        }

        $token = $session->successful() ? $session->json('accessToken') : null;
        if (! is_string($token) || $token === '') {
            throw new PortalAuthFailed("ss.ge: сессия не вернула accessToken (HTTP {$session->status()}).");
        }

        return $token;
    }

    /** @throws PortalUnavailable предел входа исчерпан — следующий запрос не отправляется */
    private function http(CookieJar $jar): PendingRequest
    {
        $timeout = (float) config('services.ssge.timeout', 30);
        if ($this->deadline !== null) {
            $left = CarbonImmutable::now()->diffInSeconds($this->deadline, false);
            if ($left <= 0) {
                throw new PortalUnavailable('ss.ge: вход длится дольше '.self::LOGIN_BUDGET.' с — повторите позже.');
            }
            $timeout = min($timeout, $left);
        }

        return Http::withUserAgent(self::USER_AGENT)
            ->withOptions(['cookies' => $jar])
            ->withoutRedirecting()
            ->connectTimeout(min(5, $timeout))->timeout($timeout);
    }

    /**
     * Идти по 3xx вручную (максимум MAX_HOPS), вернуть последний ответ и его адрес.
     *
     * @return array{0: Response, 1: string}
     */
    private function follow(CookieJar $jar, Response $response, string $url): array
    {
        for ($hop = 0; $hop < self::MAX_HOPS && $response->redirect(); $hop++) {
            $location = $response->header('Location');
            if ($location === '') {
                throw new PortalAuthFailed("ss.ge: редирект без Location при входе (HTTP {$response->status()}).");
            }
            $url = $this->absolute($location, $url);
            $this->assertHost($url);
            $response = $this->guard($this->http($jar)->get($url));
        }
        if ($response->redirect()) {
            throw new PortalAuthFailed('ss.ge: слишком длинная цепочка редиректов при входе.');
        }

        return [$response, $url];
    }

    /** Вход ходит только по https на ss.ge; форма с паролем — только на account.ss.ge. */
    private function assertHost(string $url, bool $accountOnly = false): void
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        $trusted = $accountOnly ? $host === 'account.ss.ge' : ($host === 'ss.ge' || str_ends_with($host, '.ss.ge'));
        if (($parts['scheme'] ?? '') !== 'https' || ! $trusted) {
            throw new PortalAuthFailed('ss.ge: вход ведёт на посторонний адрес ('.($host ?: 'без хоста').') — запрос не отправлен.');
        }
    }

    private function guard(Response $response): Response
    {
        if ($response->status() === 403 && str_contains($response->body(), '1010')) {
            throw new PortalUnavailable('ss.ge: Cloudflare заблокировал запрос входа (1010).');
        }
        if ($response->serverError()) {
            throw new PortalUnavailable("ss.ge: вход ответил {$response->status()}.");
        }

        return $response;
    }

    /** returnUrl берётся из адреса страницы входа: на самой странице в поле лежит шаблон. */
    private function returnUrlFrom(string $pageUrl): string
    {
        parse_str((string) parse_url($pageUrl, PHP_URL_QUERY), $query);
        $returnUrl = $query['returnUrl'] ?? null;
        if (! is_string($returnUrl) || $returnUrl === '') {
            throw new PortalAuthFailed('ss.ge: в адресе страницы входа нет returnUrl — страница входа изменилась.');
        }

        return $returnUrl;
    }

    /**
     * Форма Login (на странице ещё SendCode — её поля не берём): адрес отправки и скрытые поля.
     *
     * @return array{action: string, hidden: array<string, string>}
     */
    private function loginForm(string $html): array
    {
        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $loaded = $html !== '' && $dom->loadHTML($html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $form = null;
        if ($loaded) {
            foreach ((new DOMXPath($dom))->query('//form') ?: [] as $candidate) {
                if ($candidate instanceof DOMElement && preg_match('~/login/?$~i', (string) parse_url($candidate->getAttribute('action'), PHP_URL_PATH))) {
                    $form = $candidate;
                    break;
                }
            }
        }
        if ($form === null) {
            throw new PortalAuthFailed('ss.ge: на странице входа нет формы Login — страница входа изменилась.');
        }

        $hidden = [];
        foreach ((new DOMXPath($dom))->query('.//input[@type="hidden"][@name]', $form) ?: [] as $input) {
            if ($input instanceof DOMElement) {
                $hidden[$input->getAttribute('name')] = $input->getAttribute('value');
            }
        }

        return ['action' => $this->absolute($form->getAttribute('action'), self::ACCOUNT), 'hidden' => $hidden];
    }

    private function absolute(string $location, string $base): string
    {
        if (preg_match('~^https?://~i', $location)) {
            return $location;
        }
        $parts = parse_url($base) ?: [];
        $origin = ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '');
        if (str_starts_with($location, '/')) {
            return $origin.$location;
        }

        return $origin.rtrim(dirname($parts['path'] ?? '/'), '/').'/'.$location;
    }
}
