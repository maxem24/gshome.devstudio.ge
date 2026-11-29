<?php

namespace App\Portals\SsGe;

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
use Throwable;

/**
 * Клиент ss.ge (api-gateway.ss.ge). Цикл публикации: get-draft (слот один на аккаунт) → create-draft →
 * upload-image × N → create-application; любой сбой после create-draft освобождает слот через delete-draft.
 * Ответы читаются в одном месте каждый: draftIdFrom(), imageFrom(), publishedFrom().
 * LocationSource не реализован: форма ответа `Location<слово>` не снята (docs/GSHome/15).
 */
class SsGeClient implements PortalClient
{
    private const API = 'https://api-gateway.ss.ge/v1/';

    private const NOT_FOUND = 'Draft application not found';

    private const UPLOAD_TIMEOUT = 60;

    public function __construct(private readonly SsGeAuth $auth, private readonly SsGeMapper $mapper) {}

    public function portal(): Portal
    {
        return Portal::SsGe;
    }

    public function publish(ListingDraft $draft): PublishedRef
    {
        $this->mapper->assertPublishable($draft); // до входа и до скачивания фото
        $draftBody = $this->mapper->toDraftBody($draft);

        $this->assertSlotFree();
        $id = $this->draftIdFrom($this->send(fn (PendingRequest $http) => $http->post(self::API.'RealEstate/create-draft', $draftBody))->json());

        try {
            $images = [];
            foreach (array_values($draft->photoUrls) as $n => $url) {
                $images[] = $this->uploadPhoto($id, $url, $n);
            }
            $application = $this->mapper->toApplicationBody($draft, $id, $images);
            $payload = [
                'application' => $application,
                'paidServices' => [
                    'source' => 'Create Application', 'sourceDevice' => 'Mac OS/Chrome', 'isCreate' => true,
                    'items' => [array_filter([
                        'applicationId' => $id, 'rubric' => 'RealEstate',
                        'realEstateDealTypeId' => $application['realEstateDealTypeId'] ?? null,
                        'cityId' => $application['cityId'] ?? null,
                        'paidServices' => [], // бесплатный «стандарт»
                    ], fn ($v) => $v !== null)],
                    'purchaseOptions' => ['flow' => 1],
                ],
            ];
            $json = $this->send(fn (PendingRequest $http) => $http->post(self::API.'PaidService/create-application', $payload))->json();
            $json = is_array($json) ? $json : [];
            $detailsUrl = $this->publishedFrom($json);
        } catch (Throwable $e) {
            $this->discardDraft($id);

            throw $e;
        }

        return new PublishedRef((string) $id, 'https://home.ss.ge/ka/udzravi-qoneba/'.($detailsUrl ?? $id), $this->scrub($json));
    }

    public function update(string $externalId, ListingDraft $draft): void
    {
        $this->mapper->assertPublishable($draft);
        $id = $this->idFrom($externalId);

        $response = $this->request(fn (PendingRequest $http) => $http->get(self::API.'RealEstate/get-edit-application', ['applicationId' => $id, 'isEdit' => 'true']));
        if ($this->isNotFound($response)) {
            throw new PortalException("ss.ge: объявление {$id} не найдено для правки.");
        }
        $edit = $this->checked($response)->json();
        $body = $this->mapper->toEditBody($draft, $id, $this->existingImages(is_array($edit) ? $edit : []));

        $this->send(fn (PendingRequest $http) => $http->post(self::API.'RealEstate/create-edit-application', $body));
    }

    public function remove(string $externalId): void
    {
        $id = $this->idFrom($externalId);
        // status 3 — «удалено»; удаление мягкое, объявление уходит во вкладку удалённых.
        $this->send(fn (PendingRequest $http) => $http->post(self::API.'RealEstate/change-application-status', [
            'applicationId' => [$id], 'blockReason' => 'GS Home', 'isModeration' => true, 'status' => 3,
        ]));
    }

    public function health(): bool
    {
        try {
            $this->send(fn (PendingRequest $http) => $http->get(self::API.'Account/profile'));

            return true;
        } catch (PortalException $e) {
            Log::warning('ss.ge health: '.$e->getMessage());

            return false;
        }
    }

    /** Слот черновика один на аккаунт: занятый create-draft молча перезапишет. 500 «not found» — норма. */
    private function assertSlotFree(): void
    {
        $response = $this->request(fn (PendingRequest $http) => $http->get(self::API.'RealEstate/get-draft'));
        if ($this->isNotFound($response)) {
            return;
        }
        $this->checked($response);

        throw new PortalRejected('draft slot busy');
    }

    /** «Черновика нет» приходит как HTTP 500 или как HTTP 200 с `statusCode: 500` в теле. */
    private function isNotFound(Response $response): bool
    {
        if (! str_contains($response->body(), self::NOT_FOUND)) {
            return false;
        }

        return $response->status() === 500 || $response->json('statusCode') === 500;
    }

    /** Освободить слот после сбоя; сбой самой очистки не должен скрыть исходную ошибку. */
    private function discardDraft(int $id): void
    {
        try {
            $this->send(fn (PendingRequest $http) => $http->post(self::API.'RealEstate/delete-draft', ['applicationId' => $id]));
        } catch (Throwable $e) {
            Log::warning("ss.ge: не удалось удалить черновик {$id}: ".$e->getMessage());
        }
    }

    /** @return array{applicationImageId: int, fileName: string, isMain: bool, is360: bool, orderNo: int, imageRotation: int} */
    private function uploadPhoto(int $applicationId, string $url, int $n): array
    {
        try {
            $photo = Http::withUserAgent(SsGeAuth::USER_AGENT)->connectTimeout(5)->timeout(30)->get($url);
        } catch (ConnectionException) {
            throw new PortalUnavailable("ss.ge: не удалось скачать фото №{$n}.");
        }
        if (! $photo->successful() || $photo->body() === '') {
            throw new PortalException("ss.ge: фото №{$n} не скачалось (HTTP {$photo->status()}).");
        }
        $payload = ['applicationId' => $applicationId, 'content' => 'data:image/jpeg;base64,'.base64_encode($photo->body())];

        $json = $this->send(
            fn (PendingRequest $http) => $http->post(self::API.'RealEstate/upload-image', $payload),
            self::UPLOAD_TIMEOUT,
        )->json();
        [$imageId, $fileName] = $this->imageFrom(is_array($json) ? $json : []);

        return $this->mapper->imageEntry($imageId, $fileName, $n);
    }

    /**
     * Единственное место, где читается ответ create-draft.
     */
    private function draftIdFrom(mixed $json): int
    {
        $id = is_array($json) ? ($json['applicationId'] ?? null) : null;
        if (! is_int($id) || $id <= 0 || ($json['success'] ?? true) === false) {
            throw new PortalException('ss.ge: в ответе create-draft нет applicationId.');
        }

        return $id;
    }

    /**
     * Единственное место, где читается ответ upload-image.
     *
     * @param  array<mixed>  $json
     * @return array{0: int, 1: string} imageId, fileName
     */
    private function imageFrom(array $json): array
    {
        $id = $json['imageId'] ?? null;
        $name = $json['fileName'] ?? null;
        if (($json['isSuccess'] ?? true) === false || ! is_int($id) || ! is_string($name) || $name === '') {
            throw new PortalException('ss.ge: в ответе upload-image нет imageId или fileName.');
        }

        return [$id, $name];
    }

    /**
     * Единственное место, где читается ответ create-application. Возвращает detailsUrl (хвост адреса страницы).
     *
     * @param  array<mixed>  $json
     */
    private function publishedFrom(array $json): ?string
    {
        if (($json['application']['success'] ?? null) !== true) {
            throw new PortalException('ss.ge: create-application не подтвердил публикацию (application.success).');
        }
        $details = $json['application']['detailsUrl'] ?? null;

        return is_string($details) && $details !== '' ? $details : null;
    }

    /**
     * Фото, уже лежащие на портале, в формате поля `images`; чужих ключей не берём.
     *
     * @param  array<mixed>  $edit
     * @return list<array<string, mixed>>
     */
    private function existingImages(array $edit): array
    {
        $keys = ['applicationImageId', 'fileName', 'isMain', 'is360', 'orderNo', 'imageRotation'];
        $images = [];
        foreach (is_array($edit['images'] ?? null) ? $edit['images'] : [] as $image) {
            if (is_array($image) && isset($image['applicationImageId'], $image['fileName'])) {
                $images[] = array_intersect_key($image, array_flip($keys));
            }
        }

        return $images;
    }

    private function idFrom(string $externalId): int
    {
        if (! ctype_digit($externalId) || (int) $externalId <= 0) {
            throw new PortalException("ss.ge: некорректный id объявления «{$externalId}».");
        }

        return (int) $externalId;
    }

    /**
     * Запрос с токеном без разбора статуса. 401 — один повторный вход и повтор; второй 401 — PortalAuthFailed.
     *
     * @param  callable(PendingRequest): Response  $call
     */
    private function request(callable $call, float $timeout = 0): Response
    {
        $timeout = $timeout ?: (float) config('services.ssge.timeout', 30);

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $http = Http::withUserAgent(SsGeAuth::USER_AGENT)
                ->withToken($this->auth->token())
                ->withHeaders(['Origin' => 'https://home.ss.ge', 'Referer' => 'https://home.ss.ge/'])
                ->acceptJson()->asJson()->connectTimeout(5)->timeout($timeout);

            try {
                $response = $call($http);
            } catch (ConnectionException) {
                throw new PortalUnavailable('ss.ge: нет связи с API.');
            }
            if ($response->status() !== 401) {
                return $response;
            }
            $this->auth->forget();
        }

        throw new PortalAuthFailed('ss.ge: токен не принят даже после повторного входа.');
    }

    /** @param  callable(PendingRequest): Response  $call */
    private function send(callable $call, float $timeout = 0): Response
    {
        return $this->checked($this->request($call, $timeout));
    }

    private function checked(Response $response): Response
    {
        $status = $response->status();
        if ($status === 403 && str_contains($response->body(), '1010')) {
            throw new PortalUnavailable('ss.ge: Cloudflare заблокировал запрос (1010) — проверьте User-Agent и IP сервера.');
        }
        if ($status >= 500) {
            throw new PortalUnavailable("ss.ge ответил {$status}.");
        }
        if ($status === 400 || $status === 422) {
            $json = $response->json();
            $text = is_array($json) ? ($json['userMessage'] ?? $json['message'] ?? $json['title'] ?? null) : null;
            $text = is_string($text) && $text !== '' ? $text : 'без пояснения';
            $errors = [];
            foreach (is_array($json['errors'] ?? null) ? $json['errors'] : [] as $field => $messages) {
                $errors[(string) $field] = array_values(array_map('strval', (array) $messages));
            }

            throw new PortalRejected("ss.ge отклонил данные — {$text}", $errors);
        }
        if ($status >= 400) {
            throw new PortalException("ss.ge ответил {$status}.");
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
