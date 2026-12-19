<?php

namespace App\Portals\SsGe;

use App\Portals\Exceptions\PortalAuthFailed;
use App\Portals\Exceptions\PortalException;
use App\Portals\Exceptions\PortalOutcomeUnknown;
use App\Portals\Exceptions\PortalRejected;
use App\Portals\Exceptions\PortalSlotBusy;
use App\Portals\Exceptions\PortalUnavailable;
use App\Portals\ListingDraft;
use App\Portals\PhoneScrubber;
use App\Portals\PhotoFetcher;
use App\Portals\Portal;
use App\Portals\PortalClient;
use App\Portals\PortalError;
use App\Portals\PortalListing;
use App\Portals\PortalTables;
use App\Portals\PublishedRef;
use App\Portals\Secrets;
use Closure;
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
    /** Портал отклонил данные без объяснения (для логов; человеку — rejected_plain). */
    private const NO_REASON = 'без пояснения';

    /** Пауза перед повторным чтением статуса после create-application (мкс). */
    public const STILL_DRAFT_RECHECK_US = 1_500_000;

    private const API = 'https://api-gateway.ss.ge/v1/';

    private const NOT_FOUND = 'Draft application not found';

    private const UPLOAD_TIMEOUT = 60;

    public function __construct(private readonly SsGeAuth $auth, private readonly SsGeMapper $mapper, private readonly PhotoFetcher $photos) {}

    public function portal(): Portal
    {
        return Portal::SsGe;
    }

    /**
     * Публикация сразу: saveDraft (слот, телефон по id, фото) → publishDraft. Исход create-application неизвестен —
     * черновик остаётся; определённый отказ после создания черновика освобождает слот.
     */
    public function publish(ListingDraft $draft): PublishedRef
    {
        $id = $this->saveDraft($draft, null);

        try {
            return $this->publishDraft($id, $draft);
        } catch (PortalOutcomeUnknown $e) {
            throw $e;
        } catch (Throwable $e) {
            $this->discardDraft((int) $id);

            throw $e;
        }
    }

    /**
     * Черновик ss.ge: слот один на аккаунт, get-draft — источник истины. Свободен → create-draft + фото;
     * занят нашим ($draftId) → тот же realEstateApplicationId перезаписывается, фото заливаются заново;
     * занят чужим → PortalSlotBusy без записи. create-application отсюда недостижим (Review Focus 1).
     */
    public function saveDraft(ListingDraft $draft, ?string $draftId): string
    {
        $this->mapper->assertPublishable($draft); // до входа и до скачивания фото
        $ownId = $draftId === null ? null : $this->idFrom($draftId);

        $busy = $this->slotHolder();
        if ($busy !== null && $busy !== $ownId) {
            throw new PortalSlotBusy($busy === 0 ? null : $busy);
        }

        $body = $this->mapper->toDraftBody($draft, $this->phoneIdFor($draft));
        $body['realEstateApplicationId'] = $busy === null ? 0 : $busy;
        $id = $this->draftIdFrom($this->send(fn (PendingRequest $http) => $http->post(self::API.'RealEstate/create-draft', $body))->json());

        try {
            foreach (array_values($draft->photoUrls) as $n => $url) {
                $this->uploadPhoto($id, $url, $n);
            }
        } catch (Throwable $e) {
            if ($busy === null) {
                $this->discardDraft($id); // свежий черновик без фото никому не нужен; свой прежний не трогаем
            }

            throw $e;
        }

        return (string) $id;
    }

    public function deleteDraft(string $draftId): void
    {
        $id = $this->idFrom($draftId);
        $this->send(fn (PendingRequest $http) => $http->delete(self::API.'RealEstate/delete-draft', ['applicationId' => $id]));
    }

    /** Публикация из уже созданного черновика: фото берутся из get-draft; черновик при сбое не удаляется. */
    public function publishDraft(string $draftId, ListingDraft $draft, ?Closure $beforeCreate = null): PublishedRef
    {
        $this->mapper->assertPublishable($draft);
        $this->mapper->assertCompleteForPublish($draft); // без площадей дома и участка заявка осталась бы черновиком
        $id = $this->idFrom($draftId);

        $response = $this->request(fn (PendingRequest $http) => $http->get(self::API.'RealEstate/get-draft'));
        if ($this->isNotFound($response)) {
            throw PortalException::because('gshome.portals.errors.draft_not_found', ['portal' => 'ss.ge']);
        }
        $held = $this->checked($response)->json();
        $heldId = is_array($held) ? $this->draftSlotId($held) : null;
        if ($heldId !== $id) {
            throw new PortalSlotBusy($heldId);
        }

        $images = [];
        foreach (is_array($held['images'] ?? null) ? array_values($held['images']) : [] as $n => $image) {
            // Форма images в get-draft предположена по get-edit-application (_ASSUMED.md).
            if (is_array($image) && is_int($image['applicationImageId'] ?? null) && is_string($image['fileName'] ?? null)) {
                $images[] = $this->mapper->imageEntry($image['applicationImageId'], $image['fileName'], count($images));
            }
        }
        if ($images === [] && $draft->photoUrls !== []) {
            throw PortalException::because('gshome.portals.errors.draft_without_photos');
        }

        $payload = $this->applicationPayload($this->mapper->toApplicationBody($draft, $id, $images, $this->phoneIdFor($draft)), $id);
        $this->auth->token(); // вход — до запроса публикации: его сбой — известный исход
        $json = $this->send(function (PendingRequest $http) use ($payload, $beforeCreate): Response {
            if ($beforeCreate !== null) {
                $beforeCreate(); // после входа и чтения черновика, прямо перед запросом
            }

            return $http->post(self::API.'PaidService/create-application', $payload);
        }, outcomeUnknownFor: $id)->json();
        $json = is_array($json) ? $json : [];
        $detailsUrl = $this->publishedFrom($json);

        // ss.ge отвечает success и тогда, когда заявка не вышла и осталась черновиком (код 6): так было с домом без
        // areaOfHouse/areaOfYard (снято 30.11.2026). Черновик в слоте цел — строка остаётся черновиком с понятной причиной.
        // Одно чтение «6» сразу после запроса — ещё не доказательство: перечитываем через паузу. Если всё ещё 6 —
        // исход неизвестен (а не отказ): строка уходит в unknown с id, «Подтянуть данные» вернёт её в черновик или
        // в опубликованные. Отказ здесь открыл бы кнопку «Опубликовать» и второй create-application.
        if ($this->stillDraftAfterRecheck($id)) {
            throw (new PortalOutcomeUnknown(PortalError::text('gshome.portals.errors.ssge_still_draft', [], 'ru'), (string) $id))
                ->withKey('gshome.portals.errors.ssge_still_draft');
        }

        return new PublishedRef((string) $id, 'https://home.ss.ge/ka/udzravi-qoneba/'.($detailsUrl ?? $id), Secrets::scrub($json), (string) $id);
    }

    /**
     * Чтение объявления для сверки. Форма get-edit-application и коды applicationStatus — предположение (_ASSUMED.md).
     * Нечисловые значения числовых полей пропускаются.
     */
    public function fetch(string $externalId): PortalListing
    {
        $id = $this->idFrom($externalId);
        $response = $this->request(fn (PendingRequest $http) => $http->get(self::API.'RealEstate/get-edit-application', ['applicationId' => $id, 'isEdit' => 'true']));
        if ($this->isNotFound($response)) {
            throw PortalException::because('gshome.portals.errors.listing_not_found', ['portal' => 'ss.ge', 'id' => (string) $id]);
        }
        $edit = $this->checked($response)->json();
        $edit = is_array($edit) ? $edit : [];

        $fields = [];
        // Цена без известной валюты не читается: нельзя назвать её лари или долларами наугад (в таблице ss.ge пока только GEL).
        $currency = PortalTables::slug('ssge', 'currencies', $edit['currencyId'] ?? null);
        if ($currency !== null) {
            $fields['currency'] = $currency;
            $price = $this->numberOf($edit['price'] ?? null);
            if ($price !== null) {
                $fields[$currency === 'USD' ? 'priceUsd' : 'priceGel'] = $price;
            }
        }
        $usd = $this->numberOf($edit['priceUsd'] ?? null);
        if ($usd !== null && $currency !== 'USD') {
            $fields['priceUsd'] = $usd;
        }
        foreach (['rooms' => 'rooms', 'bedrooms' => 'bedrooms', 'floor' => 'floor', 'floorsTotal' => 'floors'] as $name => $key) {
            $value = $this->numberOf($edit[$key] ?? null);
            if ($value !== null && floor($value) === $value) { // 2.5 комнаты не округляем — пропускаем
                $fields[$name] = (int) $value;
            }
        }
        $area = $this->numberOf($edit['totalArea'] ?? null);
        if ($area !== null) {
            $fields['areaTotal'] = $area;
        }
        if (is_string($edit['descriptionGe'] ?? null)) {
            $fields['description'] = $edit['descriptionGe'];
        }

        $details = $edit['detailsUrl'] ?? null;

        return new PortalListing(
            match ($edit['applicationStatus'] ?? null) {
                // Снято вживую 30.11.2026 (isEdit=true): опубликованное — 0, чистый черновик create-draft — 6,
                // удалённое — 3. Нет кода или другой (в т. ч. 1) — не «живое»: иначе «Подтянуть» перевело бы
                // unknown в published.
                0 => 'active',
                3 => 'removed',
                default => 'draft',
            },
            $fields,
            is_array($edit['images'] ?? null) ? count($edit['images']) : 0,
            (string) $id,
            'https://home.ss.ge/ka/udzravi-qoneba/'.(is_string($details) && $details !== '' ? $details : $id),
        );
    }

    private function numberOf(mixed $value): ?float
    {
        return is_int($value) || is_float($value) || (is_string($value) && is_numeric($value)) ? (float) $value : null;
    }

    public function update(string $externalId, ListingDraft $draft): void
    {
        $this->mapper->assertPublishable($draft);
        $id = $this->idFrom($externalId);

        $response = $this->request(fn (PendingRequest $http) => $http->get(self::API.'RealEstate/get-edit-application', ['applicationId' => $id, 'isEdit' => 'true']));
        if ($this->isNotFound($response)) {
            throw PortalException::because('gshome.portals.errors.listing_not_found', ['portal' => 'ss.ge', 'id' => (string) $id]);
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
     * Подтверждённые номера аккаунта в 9 цифрах; null — ответ не разобран.
     *
     * @return ?list<string>
     */
    public function approvedPhones(): ?array
    {
        $ids = $this->approvedPhoneIds();

        return $ids === null ? null : array_map('strval', array_keys($ids));
    }

    /**
     * Подтверждённые номера: 9 цифр → `userApprovedPhoneNumberId`; null — ответ не разобран (нет userId в профиле или форма
     * списка не та). Исключения — только вход и доступность портала. Форма ответов снята с живого ss.ge 30.11.2026 (_ASSUMED.md).
     *
     * @return ?array<string, int>
     */
    public function approvedPhoneIds(): ?array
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
        // Снято 30.11.2026: {httpCode, userMessage, userApprovedPhoneNumbers: [{userApprovedPhoneNumberId, phoneNumber, isMain, …}]}.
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
                $id = $item['userApprovedPhoneNumberId'] ?? null;
                $phones[$digits] = is_int($id) ? $id : 0; // 0 — номер есть, id в ответе нет
            }
        }

        return $phones;
    }

    /** id подтверждённого номера агента; null — не известен (ответ не разобран или номера нет в списке): поле не шлём. */
    private function phoneIdFor(ListingDraft $draft): ?int
    {
        $id = ($this->approvedPhoneIds() ?? [])[$draft->contactPhone] ?? null;

        return $id === null || $id <= 0 ? null : $id;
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

    /** @return ?int null — слот свободен; id заявки, которая его держит; 0 — занят, но id не прочитан */
    private function slotHolder(): ?int
    {
        $response = $this->request(fn (PendingRequest $http) => $http->get(self::API.'RealEstate/get-draft'));
        if ($this->isNotFound($response)) {
            return null;
        }
        $json = $this->checked($response)->json();

        return (is_array($json) ? $this->draftSlotId($json) : null) ?? 0;
    }

    /**
     * Единственное место, где читается id заявки из get-draft (живой ключ `realEstateApplicationId`, ранняя форма — `applicationId`).
     *
     * @param  array<mixed>  $json
     */
    private function draftSlotId(array $json): ?int
    {
        $id = $json['realEstateApplicationId'] ?? $json['applicationId'] ?? null;
        if (is_string($id) && ctype_digit($id)) {
            $id = (int) $id;
        }

        return is_int($id) && $id > 0 ? $id : null;
    }

    /**
     * Тело PaidService/create-application: бесплатный «стандарт» без платных услуг.
     *
     * @param  array<string, mixed>  $application
     * @return array<string, mixed>
     */
    private function applicationPayload(array $application, int $id): array
    {
        return [
            'application' => $application,
            'paidServices' => [
                'source' => 'Create Application', 'sourceDevice' => 'Mac OS/Chrome', 'isCreate' => true,
                'items' => [array_filter([
                    'applicationId' => $id, 'rubric' => 'RealEstate',
                    'realEstateDealTypeId' => $application['realEstateDealTypeId'] ?? null,
                    'cityId' => $application['cityId'] ?? null,
                    'paidServices' => [],
                ], fn ($v) => $v !== null)],
                'purchaseOptions' => ['flow' => 1],
            ],
        ];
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
            $this->send(fn (PendingRequest $http) => $http->delete(self::API.'RealEstate/delete-draft', ['applicationId' => $id]));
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
            throw (new PortalException('ss.ge: в ответе create-draft нет applicationId.'))
                ->withKey('gshome.portals.errors.bad_response', ['portal' => 'ss.ge']);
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
            throw (new PortalException('ss.ge: в ответе upload-image нет imageId или fileName.'))
                ->withKey('gshome.portals.errors.bad_response', ['portal' => 'ss.ge']);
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
        // Сверх бесплатного лимита ss.ge отвечает application.success=true, а payment — отказом
        // ({"success": false, "errors": ["Balance not enough"]}, снято 30.11.2026): заявка остаётся черновиком.
        $payment = $json['payment'] ?? null;
        if (is_array($payment) && ($payment['success'] ?? null) === false) {
            $why = implode('; ', array_filter(is_array($payment['errors'] ?? null) ? $payment['errors'] : [], is_string(...)));

            throw $why === ''
                ? PortalRejected::because('gshome.portals.errors.ssge_limit')
                : PortalRejected::because('gshome.portals.errors.ssge_limit_reason', ['reason' => $why]);
        }
        if (($json['application']['success'] ?? null) !== true) {
            throw (new PortalException('ss.ge: create-application не подтвердил публикацию (application.success).'))
                ->withKey('gshome.portals.errors.outcome_unknown', ['portal' => 'ss.ge']);
        }
        $details = $json['application']['detailsUrl'] ?? null;

        return is_string($details) && $details !== '' ? $details : null;
    }

    private function idFrom(string $externalId): int
    {
        if (! ctype_digit($externalId) || (int) $externalId <= 0) {
            throw (new PortalException("ss.ge: некорректный id объявления «{$externalId}»."))
                ->withKey('gshome.portals.errors.bad_response', ['portal' => 'ss.ge']);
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
                    throw (new PortalOutcomeUnknown("ss.ge: create-application не ответил, объявление {$outcomeUnknownFor} могло опубликоваться — проверьте портал.", (string) $outcomeUnknownFor))
                        ->withKey('gshome.portals.errors.outcome_unknown', ['portal' => 'ss.ge']);
                }

                throw (new PortalUnavailable('ss.ge: нет связи с API.'))
                    ->withKey('gshome.portals.errors.no_connection', ['portal' => 'ss.ge']);
            }
            if ($response->status() !== 401) {
                return $response;
            }
            $this->auth->forget();
        }

        throw (new PortalAuthFailed('ss.ge: токен не принят даже после повторного входа.'))
            ->withKey('gshome.portals.errors.login_failed', ['portal' => 'ss.ge']);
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
            throw (new PortalUnavailable('ss.ge: Cloudflare заблокировал запрос (1010) — проверьте User-Agent и IP сервера.'))
                ->withKey('gshome.portals.errors.blocked', ['portal' => 'ss.ge']);
        }
        if ($status >= 500 && $outcomeUnknownFor !== null) {
            throw (new PortalOutcomeUnknown("ss.ge: create-application ответил {$status}, объявление {$outcomeUnknownFor} могло опубликоваться — проверьте портал.", (string) $outcomeUnknownFor))
                ->withKey('gshome.portals.errors.outcome_unknown', ['portal' => 'ss.ge']);
        }
        if ($status >= 500) {
            throw (new PortalUnavailable("ss.ge ответил {$status}."))
                ->withKey('gshome.portals.errors.status', ['portal' => 'ss.ge', 'status' => $status]);
        }
        if ($status === 400 || $status === 422) {
            $json = $response->json();
            $text = is_array($json) ? ($json['userMessage'] ?? $json['message'] ?? $json['title'] ?? null) : null;
            $text = is_string($text) && $text !== '' ? $text : self::NO_REASON;
            $errors = [];
            foreach (is_array($json['errors'] ?? null) ? $json['errors'] : [] as $field => $messages) {
                $errors[(string) $field] = array_values(array_map('strval', (array) $messages));
            }

            throw (new PortalRejected("ss.ge отклонил данные — {$text}", $errors))
                ->withKey($text === self::NO_REASON ? 'gshome.portals.errors.rejected_plain' : 'gshome.portals.errors.rejected', ['portal' => 'ss.ge', 'reason' => $text]);
        }
        if ($status >= 400) {
            throw (new PortalException("ss.ge ответил {$status}."))
                ->withKey('gshome.portals.errors.status', ['portal' => 'ss.ge', 'status' => $status]);
        }

        return $response;
    }

    private function stillDraftAfterRecheck(int $id): bool
    {
        if (! $this->stillDraft($id)) {
            return false;
        }
        usleep(self::STILL_DRAFT_RECHECK_US);

        return $this->stillDraft($id);
    }

    /** Заявка после create-application всё ещё черновик (applicationStatus 6)? Ошибка чтения — «нет»: публикация прошла. */
    private function stillDraft(int $id): bool
    {
        try {
            $edit = $this->checked($this->request(fn (PendingRequest $http) => $http->get(self::API.'RealEstate/get-edit-application', ['applicationId' => $id, 'isEdit' => 'true'])))->json();
        } catch (PortalException) {
            return false;
        }

        return is_array($edit) && ($edit['applicationStatus'] ?? null) === 6;
    }
}
