<?php

namespace App\Portals\MyHome;

use App\Portals\Exceptions\PortalAuthFailed;
use App\Portals\Exceptions\PortalException;
use App\Portals\Exceptions\PortalNotFound;
use App\Portals\Exceptions\PortalOutcomeUnknown;
use App\Portals\Exceptions\PortalRejected;
use App\Portals\Exceptions\PortalUnavailable;
use App\Portals\ListingDraft;
use App\Portals\PaysListings;
use App\Portals\PhotoFetcher;
use App\Portals\Portal;
use App\Portals\PortalClient;
use App\Portals\PortalListing;
use App\Portals\PublishedRef;
use App\Portals\Secrets;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Клиент MyHome (TNET statements). Порядок публикации: upload-image × N → один create.
 * Ответы upload-image и create сняты 30.11.2026 (id фото, uuid объявления); читаются в imageFrom() и createdIdFrom().
 * Черновик (drafts/*) — отдельные эндпоинты; saveDraft() никогда не вызывает statements/create.
 */
class MyHomeClient implements PaysListings, PortalClient
{
    /** Портал отклонил данные без объяснения (для логов; человеку — rejected_plain). */
    private const NO_REASON = 'без пояснения';

    private const API = 'https://api-statements.tnet.ge';

    /** Услуга «განცხადების დამატება» (размещение) и её срок — как кнопка «გადახდა» в кабинете (21.12.2026). */
    private const PLACEMENT_SERVICE = 22;

    private const PLACEMENT_DAYS = 30;

    private const STATIC = 'https://static-api-statements.tnet.ge';

    /** Сколько страниц по 50 листать в поисках объявления в кабинете (1000 объявлений). */
    private const CABINET_MAX_PAGES = 20;

    private const UPLOAD_TIMEOUT = 60;

    public function __construct(private readonly MyHomeAuth $auth, private readonly MyHomeMapper $mapper, private readonly PhotoFetcher $photos) {}

    public function portal(): Portal
    {
        return Portal::MyHome;
    }

    public function publish(ListingDraft $draft, ?Closure $beforeCreate = null): PublishedRef
    {
        // Без черновика: фото грузятся один раз, объявление создаётся сразу.
        return $this->create($draft, $beforeCreate);
    }

    public function saveDraft(ListingDraft $draft, ?string $draftId, ?Closure $onCreated = null): string
    {
        $this->mapper->assertPublishable($draft); // до скачивания фото и входа
        $parts = $this->formParts($draft);

        // Только drafts/create | drafts/update: statements/create отсюда недостижим.
        if ($draftId === null) {
            $json = $this->send(fn (PendingRequest $http) => $http->asMultipart()->post(self::API.'/v1/statements/drafts/create', $parts))->json();
            $id = $json['data']['id'] ?? null;
            if (! is_string($id) || $id === '') {
                throw (new PortalException('MyHome: drafts/create ответил без data.id.'))
                    ->withKey('gshome.portals.errors.bad_response', ['portal' => 'MyHome']);
            }

            return $id;
        }
        $this->send(fn (PendingRequest $http) => $http->asMultipart()->put(self::API.'/v1/statements/drafts/update/'.rawurlencode($draftId), $parts));

        return $draftId;
    }

    public function deleteDraft(string $draftId): void
    {
        $this->send(fn (PendingRequest $http) => $http->post(self::API.'/v1/statements/drafts/delete/'.rawurlencode($draftId)));
    }

    public function publishDraft(string $draftId, ListingDraft $draft, ?Closure $beforeCreate = null): PublishedRef
    {
        $ref = $this->create($draft, $beforeCreate);

        // Объявление уже создано: сбой удаления черновика его не отменяет, остаётся лишний черновик в кабинете.
        try {
            $this->deleteDraft($draftId);
        } catch (PortalException $e) {
            Log::warning('MyHome: черновик '.$draftId.' не удалён после публикации: '.$e->getMessage());
        }

        return $ref;
    }

    /**
     * Удалённое в кабинете объявление edit отдаёт 404 (снято 30.11.2026) — PortalNotFound. «Снято на портале» из
     * него делает задание (PortalAction): 404 бывает и у чужого объявления, если учётку сменили.
     *
     * @throws PortalNotFound
     */
    public function fetch(string $externalId): PortalListing
    {
        return $this->mapper->fromStatement($this->statement($externalId), $this->cabinetEntry($externalId));
    }

    public function update(string $externalId, ListingDraft $draft): void
    {
        $this->mapper->assertPublishable($draft);

        $edit = $this->statement($externalId);
        $body = $this->mapper->toUpdateBody($edit, $draft);
        $this->send(fn (PendingRequest $http) => $http->asJson()->put(self::API.'/v1/statements/update/'.rawurlencode($externalId), $body));
    }

    /**
     * Удаление, как в кабинете (снято 30.11.2026): POST statements/delete/ с JSON {"identificators": [<числовой id>]}.
     * Числовой id берётся из списка кабинета по uuid.
     */
    public function remove(string $externalId): void
    {
        $number = $this->mapper->numberFrom($this->cabinetEntry($externalId) ?? []);
        if ($number === null) {
            throw PortalException::because('gshome.portals.errors.remove_in_cabinet', ['portal' => 'MyHome']);
        }
        $json = $this->send(fn (PendingRequest $http) => $http->asJson()->post(self::API.'/v1/statements/delete/', ['identificators' => [(int) $number]]))->json();
        if (! is_array($json) || ($json['data']['deleted'] ?? null) !== true) {
            throw (new PortalException('MyHome: удаление не подтверждено порталом.'))
                ->withKey('gshome.portals.errors.delete_unconfirmed', ['portal' => 'MyHome']);
        }
    }

    /**
     * Оплата из кабинета (снято 21.12.2026, документ 14): init-statement-services (услуга 22 «размещение», 30 дней) →
     * checkout (счёт, как в кабинете) → pay с баланса. Ответ не «success» — отказ «не оплачено»: объявление остаётся в
     * «Unpaid», агент пополняет баланс и жмёт «Оплатить».
     */
    public function pay(string $externalId): void
    {
        $init = $this->send(fn (PendingRequest $http) => $http->asJson()->post(self::API.'/v2/payments/init-statement-services', [
            'statement_uuids' => [$externalId],
            'service_types' => [['id' => self::PLACEMENT_SERVICE, 'day' => self::PLACEMENT_DAYS]],
        ]))->json();
        $payment = is_array($init) ? ($init['data']['payment_uuid'] ?? null) : null;
        if (! is_string($payment) || $payment === '') {
            throw (new PortalException('MyHome: init-statement-services ответил без payment_uuid.'))
                ->withKey('gshome.portals.errors.bad_response', ['portal' => 'MyHome']);
        }
        $checkout = $this->send(fn (PendingRequest $http) => $http->get(self::API.'/v2/payments/checkout', ['payment_uuid' => $payment]))->json();
        $price = is_array($checkout) ? ($checkout['data']['total_price'] ?? null) : null;

        try {
            $paid = $this->send(fn (PendingRequest $http) => $http->asJson()->post(self::API.'/v2/payments/pay', [
                'payment_uuid' => $payment,
                'pay_method' => 'balance',
                'redirect_url' => 'https://statements.myhome.ge/ka/status/pending?referrer=myhome',
                'source' => 'my_statements',
                'platform' => 'Web',
            ]))->json();
        } catch (PortalRejected $e) { // 4xx: ответ при нехватке баланса не снят — считаем его отказом в оплате
            throw (new PortalRejected('MyHome: оплата не прошла — '.$e->getMessage()))
                ->withKey('gshome.portals.errors.myhome_not_paid', ['portal' => 'MyHome']);
        }
        $status = is_array($paid) ? ($paid['data']['status'] ?? null) : null;
        if ($status !== 'success') {
            throw (new PortalRejected('MyHome: оплата не прошла (статус '.(is_scalar($status) ? (string) $status : 'нет').', счёт '.(is_scalar($price) ? (string) $price : '?').' ₾).'))
                ->withKey('gshome.portals.errors.myhome_not_paid', ['portal' => 'MyHome']);
        }
        Log::info('MyHome: объявление '.$externalId.' оплачено с баланса ('.(is_scalar($price) ? (string) $price : '?').' ₾).');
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

    /**
     * Загрузка фото + POST statements/create. Исход неизвестен при обрыве, 5xx и ответе без uuid.
     * Номер и ссылка — из списка кабинета; их отсутствие не ошибка. $beforeCreate — прямо перед POST create.
     *
     * @param  ?Closure(): void  $beforeCreate
     */
    private function create(ListingDraft $draft, ?Closure $beforeCreate = null): PublishedRef
    {
        $this->mapper->assertPublishable($draft); // до скачивания фото и входа
        $this->mapper->assertCompleteForPublish($draft); // черновик принимает и неполное, публикация — нет
        $parts = $this->formParts($draft);

        $json = $this->send(function (PendingRequest $http) use ($parts, $beforeCreate): Response {
            if ($beforeCreate !== null) {
                $beforeCreate(); // после входа и фото, прямо перед запросом
            }

            return $http->asMultipart()->post(self::API.'/v1/statements/create', $parts);
        }, outcomeUnknown: true)->json();
        $json = is_array($json) ? $json : [];
        $uuid = $this->createdIdFrom($json);

        // Номера в ответе create и edit нет: он есть только в списке кабинета (снято 30.11.2026).
        // Объявление уже создано: отсюда ничто не бросает (иначе uuid потерян, черновик не удалён и «Опубликовать»
        // дало бы дубль). Сбой списка — номер null, его допишет чтение после публикации или «Подтянуть данные».
        try {
            $number = $this->mapper->numberFrom($this->cabinetEntry($uuid) ?? []);
        } catch (PortalException $e) {
            Log::warning('MyHome: номер объявления '.$uuid.' не прочитан после публикации: '.$e->getMessage());
            $number = null;
        }

        return new PublishedRef($uuid, $number === null ? null : $this->mapper->publicUrl($number), Secrets::scrub($json), $number);
    }

    /** @return list<array{name: string, contents: string}> поля multipart; фото загружаются здесь */
    private function formParts(ListingDraft $draft): array
    {
        $images = [];
        foreach (array_values($draft->photoUrls) as $url) {
            $images[] = $this->uploadPhoto($url);
        }
        $parts = [];
        foreach ($this->mapper->toFormFields($draft, $images) as $name => $value) {
            $parts[] = ['name' => $name, 'contents' => $value];
        }

        return $parts;
    }

    /**
     * Запись объявления в списке кабинета (GET users/statements без фильтра статуса, свежие сверху): числовой id и
     * статус по сайтам. Поиск `q` ищет по номеру, но не по uuid (снято 30.11.2026), поэтому страницы листаются до
     * находки: свежее объявление — с первого запроса, у аккаунта на ~280 объявлений — до 6. null — не нашлась за
     * CABINET_MAX_PAGES страниц или список не ответил (сверка не должна падать из-за него).
     *
     * @return array<string, mixed>|null
     */
    private function cabinetEntry(string $uuid): ?array
    {
        for ($page = 1; $page <= self::CABINET_MAX_PAGES; $page++) {
            try {
                $json = $this->send(fn (PendingRequest $http) => $http->get(self::API.'/v1/users/statements', [
                    'q' => '', 'order_by' => 'update_date_desc', 'page' => $page, 'per_page' => 50,
                ]))->json('data');
            } catch (PortalAuthFailed|PortalUnavailable $e) {
                throw $e;
            } catch (PortalException) {
                return null;
            }
            $items = is_array($json) && is_array($json['data'] ?? null) ? $json['data'] : [];
            foreach ($items as $item) {
                if (is_array($item) && ($item['uuid'] ?? null) === $uuid) {
                    return $item;
                }
            }
            $last = is_array($json) && is_int($json['last_page'] ?? null) ? $json['last_page'] : $page;
            if ($items === [] || $page >= $last) {
                return null;
            }
        }

        return null;
    }

    /** @return array<string, mixed> data.statement из GET edit/{uuid} */
    private function statement(string $uuid): array
    {
        $edit = $this->send(fn (PendingRequest $http) => $http->get(self::API.'/v1/statements/edit/'.rawurlencode($uuid)))->json('data.statement');
        if (! is_array($edit)) {
            throw (new PortalException('MyHome: в ответе edit нет data.statement.'))
                ->withKey('gshome.portals.errors.bad_response', ['portal' => 'MyHome']);
        }

        return $edit;
    }

    /** @return array{image_id: int|string, url: string} */
    private function uploadPhoto(string $url): array
    {
        $body = $this->photos->fetchJpeg($url);
        $name = (pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_FILENAME) ?: 'photo').'.jpg';

        $json = $this->send(
            fn (PendingRequest $http) => $http->attach('image', $body, $name)->post(self::STATIC.'/v1/files/upload-image', ['type' => 1]),
            self::UPLOAD_TIMEOUT,
        )->json();

        return $this->imageFrom(is_array($json) ? $json : []);
    }

    /**
     * Единственное место, где читается ответ upload-image (data.id → image_id в теле объявления).
     *
     * @param  array<mixed>  $json
     * @return array{image_id: int|string, url: string}
     */
    private function imageFrom(array $json): array
    {
        $id = $json['data']['id'] ?? null;
        $url = $json['data']['url'] ?? null;
        if ((! is_int($id) && ! is_string($id)) || $id === '' || ! is_string($url) || $url === '') {
            throw (new PortalException('MyHome: в ответе upload-image нет data.id или data.url.'))
                ->withKey('gshome.portals.errors.bad_response', ['portal' => 'MyHome']);
        }

        return ['image_id' => $id, 'url' => $url];
    }

    /**
     * Единственное место, где читается ответ create: data.uuid (запасной путь data.data.uuid — из скриптов кабинета).
     * Запрос уже принят (2xx), поэтому без uuid исход неизвестен, а не ошибка.
     *
     * @param  array<mixed>  $json
     */
    private function createdIdFrom(array $json): string
    {
        $id = $json['data']['uuid'] ?? $json['data']['data']['uuid'] ?? null;
        if (! is_string($id) || $id === '') {
            throw (new PortalOutcomeUnknown('MyHome: create ответил без uuid объявления — объявление могло появиться, проверьте портал.'))
                ->withKey('gshome.portals.errors.outcome_unknown', ['portal' => 'MyHome']);
        }

        return $id;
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
                    throw (new PortalOutcomeUnknown('MyHome: create не ответил (обрыв или таймаут) — объявление могло появиться, проверьте портал.'))
                        ->withKey('gshome.portals.errors.outcome_unknown', ['portal' => 'MyHome']);
                }

                throw (new PortalUnavailable('MyHome: нет связи с API.'))
                    ->withKey('gshome.portals.errors.no_connection', ['portal' => 'MyHome']);
            }
            if ($response->status() !== 401) {
                return $this->checked($response, $outcomeUnknown);
            }
            $this->auth->forget();
        }

        throw (new PortalAuthFailed('MyHome: токен не принят даже после повторного входа.'))
            ->withKey('gshome.portals.errors.login_failed', ['portal' => 'MyHome']);
    }

    private function checked(Response $response, bool $outcomeUnknown = false): Response
    {
        $status = $response->status();
        if ($status === 403 && str_contains($response->body(), '1010')) {
            throw (new PortalUnavailable('MyHome: Cloudflare заблокировал запрос (1010) — проверьте User-Agent и IP сервера.'))
                ->withKey('gshome.portals.errors.blocked', ['portal' => 'MyHome']);
        }
        if ($status === 403 && stripos($response->body(), 'cloudflare') !== false) {
            throw PortalException::because('gshome.portals.errors.myhome_photo_blocked');
        }
        if ($status >= 500 && $outcomeUnknown) {
            throw (new PortalOutcomeUnknown("MyHome: create ответил {$status} — объявление могло появиться, проверьте портал."))
                ->withKey('gshome.portals.errors.outcome_unknown', ['portal' => 'MyHome']);
        }
        if ($status >= 500) {
            throw (new PortalUnavailable("MyHome ответил {$status}."))
                ->withKey('gshome.portals.errors.status', ['portal' => 'MyHome', 'status' => $status]);
        }
        if ($status === 422) {
            $errors = [];
            $json = $response->json();
            foreach (is_array($json['errors'] ?? null) ? $json['errors'] : [] as $field => $messages) {
                // Живой create (30.11.2026) отдаёт список троек ["validation", "<поле>", "<текст>"].
                $triple = is_int($field) && is_array($messages) && count($messages) === 3 ? array_values($messages) : null;
                if ($triple !== null && is_string($triple[1]) && is_string($triple[2])) {
                    $errors[$triple[1]][] = $triple[2];

                    continue;
                }
                $messages = is_array($messages) ? $messages : [$messages];
                // Сообщения бывают вложенными массивами (снято 30.11.2026 на create): берём все строки на любой глубине.
                $flat = [];
                array_walk_recursive($messages, function (mixed $m) use (&$flat): void {
                    if (is_scalar($m)) {
                        $flat[] = (string) $m;
                    }
                });
                $errors[(string) $field] = $flat;
            }
            $text = $errors === []
                ? (is_array($json) && is_string($json['message'] ?? null) ? $json['message'] : self::NO_REASON)
                : implode('; ', array_map(fn ($f, $m) => $f.': '.implode(', ', $m), array_keys($errors), $errors));

            throw (new PortalRejected("MyHome отклонил данные — {$text}", $errors))
                ->withKey($text === self::NO_REASON ? 'gshome.portals.errors.rejected_plain' : 'gshome.portals.errors.rejected', ['portal' => 'MyHome', 'reason' => $text]);
        }
        if ($status === 404) {
            throw (new PortalNotFound('MyHome ответил 404: объекта нет (или он не этой учётки).'))
                ->withKey('gshome.portals.action.not_found', ['portal' => 'MyHome']);
        }
        if ($status >= 400) {
            throw (new PortalException("MyHome ответил {$status}."))
                ->withKey('gshome.portals.errors.status', ['portal' => 'MyHome', 'status' => $status]);
        }

        return $response;
    }
}
