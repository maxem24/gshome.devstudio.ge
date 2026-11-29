<?php

namespace App\Portals\MyHome;

use App\Portals\Exceptions\PortalAuthFailed;
use App\Portals\Exceptions\PortalException;
use App\Portals\Exceptions\PortalRejected;
use App\Portals\Exceptions\PortalUnavailable;
use App\Portals\ListingDraft;
use App\Portals\Portal;
use App\Portals\PortalClient;
use App\Portals\PublishedRef;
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

    public function __construct(private readonly MyHomeAuth $auth, private readonly MyHomeMapper $mapper) {}

    public function portal(): Portal
    {
        return Portal::MyHome;
    }

    public function publish(ListingDraft $draft): PublishedRef
    {
        $this->mapper->assertPublishable($draft); // до скачивания фото и входа

        $images = [];
        foreach (array_values($draft->photoUrls) as $n => $url) {
            $images[] = $this->uploadPhoto($url, $n);
        }

        $fields = $this->mapper->toFormFields($draft, $images);
        $parts = [];
        foreach ($fields as $name => $value) {
            $parts[] = ['name' => $name, 'contents' => $value];
        }
        $json = $this->send(fn (PendingRequest $http) => $http->asMultipart()->post(self::API.'/v1/statements/create', $parts))->json();
        $json = is_array($json) ? $json : [];
        $id = $this->createdIdFrom($json);

        return new PublishedRef($id, "https://www.myhome.ge/pr/{$id}/", $this->scrub($json));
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

    public function health(): bool
    {
        try {
            $this->send(fn (PendingRequest $http) => $http->get(self::API.'/v1/locations/cities'));

            return true;
        } catch (PortalException $e) {
            Log::warning('MyHome health: '.$e->getMessage());

            return false;
        }
    }

    /** @return array{image_id: int|string, url: string} */
    private function uploadPhoto(string $url, int $n): array
    {
        try {
            $photo = Http::withUserAgent(MyHomeAuth::USER_AGENT)->connectTimeout(5)->timeout(30)->get($url);
        } catch (ConnectionException) {
            throw new PortalUnavailable("MyHome: не удалось скачать фото №{$n}.");
        }
        if (! $photo->successful() || $photo->body() === '') {
            throw new PortalException("MyHome: фото №{$n} не скачалось (HTTP {$photo->status()}).");
        }
        $name = basename((string) parse_url($url, PHP_URL_PATH)) ?: 'photo.jpg';

        $json = $this->send(
            fn (PendingRequest $http) => $http->attach('file', $photo->body(), $name)->post(self::STATIC.'/v1/files/upload-image'),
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
     * Единственное место, где читается ответ create (форма предположена, не снята).
     *
     * @param  array<mixed>  $json
     */
    private function createdIdFrom(array $json): string
    {
        $id = $json['data']['id'] ?? null;
        if ((! is_int($id) && ! is_string($id)) || $id === '') {
            throw new PortalException('MyHome: в ответе create нет id объявления (форма ответа не снята, спайк S3).');
        }

        return (string) $id;
    }

    /**
     * Запрос с токеном. 401 — один повторный вход и повтор; второй 401 — PortalAuthFailed.
     *
     * @param  callable(PendingRequest): Response  $call
     */
    private function send(callable $call, float $timeout = 0): Response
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
                throw new PortalUnavailable('MyHome: нет связи с API.');
            }
            if ($response->status() !== 401) {
                return $this->checked($response);
            }
            $this->auth->forget();
        }

        throw new PortalAuthFailed('MyHome: токен не принят даже после повторного входа.');
    }

    private function checked(Response $response): Response
    {
        $status = $response->status();
        if ($status === 403 && str_contains($response->body(), '1010')) {
            throw new PortalUnavailable('MyHome: Cloudflare заблокировал запрос (1010) — проверьте User-Agent и IP сервера.');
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

    /**
     * Убрать из ответа всё, что похоже на секрет: PublishedRef::$response попадает в базу и журнал.
     *
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    private function scrub(array $data): array
    {
        $clean = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match('/token|authorization|password|secret/i', $key)) {
                continue;
            }
            $clean[$key] = is_array($value) ? $this->scrub($value) : $value;
        }

        return $clean;
    }
}
