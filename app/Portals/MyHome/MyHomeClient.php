<?php

namespace App\Portals\MyHome;

use App\Portals\Exceptions\PortalAuthFailed;
use App\Portals\Exceptions\PortalException;
use App\Portals\Exceptions\PortalOutcomeUnknown;
use App\Portals\Exceptions\PortalRejected;
use App\Portals\Exceptions\PortalUnavailable;
use App\Portals\ListingDraft;
use App\Portals\PhotoFetcher;
use App\Portals\Portal;
use App\Portals\PortalClient;
use App\Portals\PublishedRef;
use App\Portals\Secrets;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Клиент MyHome (TNET statements). Порядок публикации: upload-image × N → один create.
 * Форма ответов upload и create не снята (спайк S3): читаются в imageFrom() и createdIdFrom().
 */
class MyHomeClient implements PortalClient
{
    private const API = 'https://api-statements.tnet.ge';

    private const STATIC = 'https://static-api-statements.tnet.ge';

    private const UPLOAD_TIMEOUT = 60;

    public function __construct(private readonly MyHomeAuth $auth, private readonly MyHomeMapper $mapper, private readonly PhotoFetcher $photos) {}

    public function portal(): Portal
    {
        return Portal::MyHome;
    }

    public function publish(ListingDraft $draft): PublishedRef
    {
        $this->mapper->assertPublishable($draft); // до скачивания фото и входа

        $images = [];
        foreach (array_values($draft->photoUrls) as $url) {
            $images[] = $this->uploadPhoto($url);
        }

        $fields = $this->mapper->toFormFields($draft, $images);
        $parts = [];
        foreach ($fields as $name => $value) {
            $parts[] = ['name' => $name, 'contents' => $value];
        }
        // Обрыв, 5xx и ответ без id — исход неизвестен (PortalOutcomeUnknown): повтор дал бы дубль.
        $json = $this->send(fn (PendingRequest $http) => $http->asMultipart()->post(self::API.'/v1/statements/create', $parts), outcomeUnknown: true)->json();
        $json = is_array($json) ? $json : [];
        $id = $this->createdIdFrom($json);

        return new PublishedRef($id, "https://www.myhome.ge/pr/{$id}/", Secrets::scrub($json));
    }

    public function update(string $externalId, ListingDraft $draft): void
    {
        $this->mapper->assertPublishable($draft);

        $edit = $this->send(fn (PendingRequest $http) => $http->get(self::API.'/v1/statements/edit/'.rawurlencode($externalId)))->json('data.statement');
        if (! is_array($edit)) {
            throw new PortalException('MyHome: в ответе edit нет data.statement.');
        }
        $body = $this->mapper->toUpdateBody($edit, $draft);
        $this->send(fn (PendingRequest $http) => $http->asJson()->put(self::API.'/v1/statements/update/'.rawurlencode($externalId), $body));
    }

    public function remove(string $externalId): void
    {
        throw new PortalException('MyHome: снятие объявления недоступно, пока не снят его эндпоинт (спайк S3).');
    }

    public function verify(): void
    {
        $this->send(fn (PendingRequest $http) => $http->get(self::API.'/v1/locations/cities'));
    }

    public function health(): bool
    {
        try {
            $this->verify();

            return true;
        } catch (PortalException $e) {
            Log::warning('MyHome health: '.$e->getMessage());

            return false;
        }
    }

    /** @return array{image_id: int|string, url: string} */
    private function uploadPhoto(string $url): array
    {
        $body = $this->photos->fetch($url);
        $name = basename((string) parse_url($url, PHP_URL_PATH)) ?: 'photo.jpg';

        $json = $this->send(
            fn (PendingRequest $http) => $http->attach('file', $body, $name)->post(self::STATIC.'/v1/files/upload-image'),
            self::UPLOAD_TIMEOUT,
        )->json();

        return $this->imageFrom(is_array($json) ? $json : []);
    }

    /**
     * Единственное место, где читается ответ upload-image (форма предположена, не снята).
     *
     * @param  array<mixed>  $json
     * @return array{image_id: int|string, url: string}
     */
    private function imageFrom(array $json): array
    {
        $id = $json['data']['image_id'] ?? null;
        $url = $json['data']['url'] ?? null;
        if ((! is_int($id) && ! is_string($id)) || $id === '' || ! is_string($url) || $url === '') {
            throw new PortalException('MyHome: в ответе upload-image нет image_id или url (форма ответа не снята, спайк S3).');
        }

        return ['image_id' => $id, 'url' => $url];
    }

    /**
     * Единственное место, где читается ответ create (форма предположена, не снята). Запрос уже принят (2xx),
     * поэтому без id исход неизвестен, а не ошибка.
     *
     * @param  array<mixed>  $json
     */
    private function createdIdFrom(array $json): string
    {
        $id = $json['data']['id'] ?? null;
        if ((! is_int($id) && ! is_string($id)) || $id === '') {
            throw new PortalOutcomeUnknown('MyHome: create ответил без id объявления (форма ответа не снята, спайк S3) — объявление могло появиться, проверьте портал.');
        }

        return (string) $id;
    }

    /**
     * Запрос с токеном. 401 — один повторный вход и повтор; второй 401 — PortalAuthFailed.
     * $outcomeUnknown — только для create: обрыв, таймаут и 5xx самого запроса значат «исход неизвестен».
     * Токен берётся до запроса, поэтому сбой входа сюда не попадает и остаётся PortalAuthFailed / PortalUnavailable.
     *
     * @param  callable(PendingRequest): Response  $call
     */
    private function send(callable $call, float $timeout = 0, bool $outcomeUnknown = false): Response
    {
        $timeout = $timeout ?: (float) config('services.myhome.timeout', 30);

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $http = Http::withUserAgent(MyHomeAuth::USER_AGENT)
                ->withHeaders([
                    'Global-Authorization' => $this->auth->token(),
                    'x-website-key' => 'myhome',
                    'x-referrer-key' => 'myhome',
                    'locale' => 'ka',
                    'Origin' => 'https://statements.myhome.ge',
                    'Referer' => 'https://statements.myhome.ge/',
                ])
                ->acceptJson()->connectTimeout(5)->timeout($timeout);

            try {
                $response = $call($http);
            } catch (ConnectionException) {
                if ($outcomeUnknown) {
                    throw new PortalOutcomeUnknown('MyHome: create не ответил (обрыв или таймаут) — объявление могло появиться, проверьте портал.');
                }

                throw new PortalUnavailable('MyHome: нет связи с API.');
            }
            if ($response->status() !== 401) {
                return $this->checked($response, $outcomeUnknown);
            }
            $this->auth->forget();
        }

        throw new PortalAuthFailed('MyHome: токен не принят даже после повторного входа.');
    }

    private function checked(Response $response, bool $outcomeUnknown = false): Response
    {
        $status = $response->status();
        if ($status === 403 && str_contains($response->body(), '1010')) {
            throw new PortalUnavailable('MyHome: Cloudflare заблокировал запрос (1010) — проверьте User-Agent и IP сервера.');
        }
        if ($status >= 500 && $outcomeUnknown) {
            throw new PortalOutcomeUnknown("MyHome: create ответил {$status} — объявление могло появиться, проверьте портал.");
        }
        if ($status >= 500) {
            throw new PortalUnavailable("MyHome ответил {$status}.");
        }
        if ($status === 422) {
            $errors = [];
            $json = $response->json();
            foreach (is_array($json['errors'] ?? null) ? $json['errors'] : [] as $field => $messages) {
                $errors[(string) $field] = array_values(array_map('strval', (array) $messages));
            }
            $text = $errors === []
                ? (is_array($json) && is_string($json['message'] ?? null) ? $json['message'] : 'без пояснения')
                : implode('; ', array_map(fn ($f, $m) => $f.': '.implode(', ', $m), array_keys($errors), $errors));

            throw new PortalRejected("MyHome отклонил данные — {$text}", $errors);
        }
        if ($status >= 400) {
            throw new PortalException("MyHome ответил {$status}.");
        }

        return $response;
    }
}
