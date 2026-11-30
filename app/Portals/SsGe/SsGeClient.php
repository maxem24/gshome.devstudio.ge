<?php

namespace App\Portals\SsGe;

use App\Portals\Exceptions\PortalAuthFailed;
use App\Portals\Exceptions\PortalException;
use App\Portals\Exceptions\PortalOutcomeUnknown;
use App\Portals\Exceptions\PortalRejected;
use App\Portals\Exceptions\PortalUnavailable;
use App\Portals\ListingDraft;
use App\Portals\PhoneScrubber;
use App\Portals\PhotoFetcher;
use App\Portals\Portal;
use App\Portals\PortalClient;
use App\Portals\PortalListing;
use App\Portals\PublishedRef;
use App\Portals\Secrets;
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

    public function __construct(private readonly SsGeAuth $auth, private readonly SsGeMapper $mapper, private readonly PhotoFetcher $photos) {}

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
            // Вход — до запроса публикации: его сбой (1010, логин) — известный исход, черновик удаляется.
            $this->auth->token();
            // Неизвестным считается только обрыв / таймаут / 5xx самого create-application (см. request()).
            $json = $this->send(fn (PendingRequest $http) => $http->post(self::API.'PaidService/create-application', $payload), outcomeUnknownFor: $id)->json();
            $json = is_array($json) ? $json : [];
            $detailsUrl = $this->publishedFrom($json);
        } catch (PortalOutcomeUnknown $e) {
            throw $e;
        } catch (Throwable $e) {
            $this->discardDraft($id);

            throw $e;
        }

        return new PublishedRef((string) $id, 'https://home.ss.ge/ka/udzravi-qoneba/'.($detailsUrl ?? $id), Secrets::scrub($json));
    }

    // Заглушки Task 2: Task 3 заменит их настоящей реализацией.
    public function saveDraft(ListingDraft $draft, ?string $draftId): string
    {
        throw new PortalException('not implemented yet');
    }

    public function deleteDraft(string $draftId): void
    {
        throw new PortalException('not implemented yet');
    }

    public function publishDraft(string $draftId, ListingDraft $draft): PublishedRef
    {
        throw new PortalException('not implemented yet');
    }

    public function fetch(string $externalId): PortalListing
    {
        throw new PortalException('not implemented yet');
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
        $body = $this->mapper->toEditBody($draft, $id, is_array($edit) ? $edit : []);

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

    public function verify(): void
    {
        $this->profileUserId();
    }

    /**
     * Подтверждённые номера аккаунта в 9 цифрах; null — ответ не разобран (нет userId в профиле или форма
     * списка не та). Исключения — только вход и доступность портала. Форма ответов снята с живого ss.ge 30.11.2026 (_ASSUMED.md).
     *
     * @return ?list<string>
     */
    public function approvedPhones(): ?array
    {
        try {
            $userId = $this->profileUserId();
            if ($userId === null) {
                return null;
            }

            $json = $this->send(fn (PendingRequest $http) => $http->get(self::API.'Account/user-approved-phone-number-list-with-phone-check', ['userId' => $userId]))->json();
        } catch (PortalAuthFailed|PortalUnavailable $e) {
            throw $e;
        } catch (PortalException) {
            return null; // форма запроса предположена: 4xx значит «не разобрано», а не сбой входа
        }
        if (! is_array($json)) {
            return null;
        }
        // Снято 30.11.2026: {httpCode, userMessage, userApprovedPhoneNumbers: [{phoneNumber, isMain, …}]}.
        $items = array_is_list($json) ? $json : ($json['userApprovedPhoneNumbers'] ?? null);
        if (! is_array($items)) {
            return null;
        }

        $phones = [];
        foreach ($items as $item) {
            $number = is_array($item) ? ($item['phoneNumber'] ?? null) : null;
            if (! is_string($number) && ! is_int($number)) {
                return null;
            }
            $digits = PhoneScrubber::nineDigits((string) $number);
            if ($digits !== '') {
                $phones[] = $digits;
            }
        }

        return $phones;
    }

    /** Профиль — лёгкий запрос проверки; userId нужен списку подтверждённых номеров. */
    private function profileUserId(): ?string
    {
        $userId = $this->send(fn (PendingRequest $http) => $http->get(self::API.'Account/profile'))->json('userId');

        return (is_string($userId) || is_int($userId)) && $userId !== '' ? (string) $userId : null;
    }

    public function health(): bool
    {
        try {
            $this->verify();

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
        $busy = $this->checked($response)->json('applicationId');

        // Какая заявка держит слот — чтобы человек нашёл её в кабинете ss.ge.
        throw new PortalRejected(is_int($busy) || (is_string($busy) && $busy !== '') ? "draft slot busy: application {$busy}" : 'draft slot busy');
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
        $photo = $this->photos->fetchImage($url);
        $payload = ['applicationId' => $applicationId, 'content' => "data:{$photo['mime']};base64,".base64_encode($photo['body'])];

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

    private function idFrom(string $externalId): int
    {
        if (! ctype_digit($externalId) || (int) $externalId <= 0) {
            throw new PortalException("ss.ge: некорректный id объявления «{$externalId}».");
        }

        return (int) $externalId;
    }

    /**
     * Запрос с токеном без разбора статуса. 401 — один повторный вход и повтор; второй 401 — PortalAuthFailed.
     * $outcomeUnknownFor — id черновика, только для create-application: обрыв или таймаут самого запроса
     * значат «исход неизвестен» (PortalOutcomeUnknown), а не «портал недоступен».
     *
     * @param  callable(PendingRequest): Response  $call
     */
    private function request(callable $call, float $timeout = 0, ?int $outcomeUnknownFor = null): Response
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
                if ($outcomeUnknownFor !== null) {
                    throw new PortalOutcomeUnknown("ss.ge: create-application не ответил, объявление {$outcomeUnknownFor} могло опубликоваться — проверьте портал.", (string) $outcomeUnknownFor);
                }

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
    private function send(callable $call, float $timeout = 0, ?int $outcomeUnknownFor = null): Response
    {
        return $this->checked($this->request($call, $timeout, $outcomeUnknownFor), $outcomeUnknownFor);
    }

    private function checked(Response $response, ?int $outcomeUnknownFor = null): Response
    {
        $status = $response->status();
        if ($status === 403 && str_contains($response->body(), '1010')) {
            throw new PortalUnavailable('ss.ge: Cloudflare заблокировал запрос (1010) — проверьте User-Agent и IP сервера.');
        }
        if ($status >= 500 && $outcomeUnknownFor !== null) {
            throw new PortalOutcomeUnknown("ss.ge: create-application ответил {$status}, объявление {$outcomeUnknownFor} могло опубликоваться — проверьте портал.", (string) $outcomeUnknownFor);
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
}
