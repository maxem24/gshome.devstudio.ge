<?php

namespace App\Portals\SsGe;

use App\Models\PortalAccount;
use App\Portals\Exceptions\PortalAuthFailed;
use App\Portals\Exceptions\PortalException;
use App\Portals\Exceptions\PortalOutcomeUnknown;
use App\Portals\Exceptions\PortalRejected;
use App\Portals\Exceptions\PortalUnavailable;
use App\Portals\PortalError;
use App\RealEstate\Collector\CollectorApi;
use App\RealEstate\Collector\CollectorApiException;
use App\RealEstate\Collector\PortalRequestResult;

/**
 * Запросы к ss.ge руками сборщика агента через API порталов Real Estate (16_API_порталы.md).
 * Решает статус записи: done — ответ портала (любой); failed/expired — на портал не уходило; unknown — могло уйти.
 * Автоповторов два и по одному: 401 портала — session и повтор; login_mismatch — дослать учётку и повтор.
 * Каждый запрос — новый request_key: «{префикс}-{n}».
 */
class CollectorSsGeGateway implements SsGeGateway
{
    private int $sequence = 0;

    public function __construct(
        private readonly CollectorApi $api,
        private readonly PortalAccount $account,
        private readonly string $keyPrefix,
    ) {}

    public function session(): array
    {
        $result = $this->submitWithCredentials(['op' => 'session']);
        $done = $result->result ?? [];

        return [
            'login' => is_string($done['login'] ?? null) ? $done['login'] : $this->account->login,
            'profile_id' => is_string($done['profile_id'] ?? null) || is_int($done['profile_id'] ?? null) ? (string) $done['profile_id'] : null,
        ];
    }

    public function http(string $method, string $path, array $query = [], ?array $json = null, bool $create = false, ?int $draftId = null): SsGeResponse
    {
        $body = array_filter(['op' => 'http', 'method' => $method, 'path' => $path, 'query' => $query === [] ? null : $query, 'json' => $json], fn ($v) => $v !== null);
        $response = SsGeResponse::fromResult($this->submitWithCredentials($body, $create, $draftId)->result ?? []);
        if ($response->status !== 401) {
            return $response;
        }

        // Сборщик сам не перевходит: вход и один повтор (для create-application безопасно — 401 значит «не принят»).
        $this->session();
        $response = SsGeResponse::fromResult($this->submitWithCredentials($body, $create, $draftId)->result ?? []);
        if ($response->status === 401) {
            throw $this->keyed(PortalAuthFailed::class, 'auth_failed');
        }

        return $response;
    }

    public function upload(string $photoUrl, int $applicationId): SsGeResponse
    {
        $body = [
            'op' => 'upload_from_url', 'photo_url' => $photoUrl, 'path' => 'RealEstate/upload-image',
            'field' => 'content', 'extra_fields' => ['applicationId' => $applicationId],
        ];
        $response = SsGeResponse::fromResult($this->submitWithCredentials($body)->result ?? []);
        if ($response->status !== 401) {
            return $response;
        }

        // Токен сборщика истёк посреди фото: вход и один повтор, иначе учётка зря станет «вход не удался».
        $this->session();
        $response = SsGeResponse::fromResult($this->submitWithCredentials($body)->result ?? []);
        if ($response->status === 401) {
            throw $this->keyed(PortalAuthFailed::class, 'auth_failed');
        }

        return $response;
    }

    /**
     * login_mismatch — у сборщика нет учётки агента или другая (привязали, а PUT ещё не дошёл): дослать и один повтор.
     *
     * @param  array<string, mixed>  $body
     */
    private function submitWithCredentials(array $body, bool $create = false, ?int $draftId = null): PortalRequestResult
    {
        $result = $this->submit($body, $create, $draftId);
        if ($result->status === 'failed' && $result->errorCode === 'login_mismatch') {
            $this->pushCredentials();
            $result = $this->submit($body, $create, $draftId);
        }

        return $this->outcome($result, $create, $draftId);
    }

    /**
     * Сбой связи с сайтом на запросе публикации (create): запрос мог уже стоять в очереди и выполниться.
     * Тот же request_key сайт отдаёт той же записью и повторно не ставит — переспрашиваем им; не вышло —
     * «исход неизвестен», а не «не начато»: повторная публикация на ss.ge платная.
     *
     * @param  array<string, mixed>  $body
     */
    private function submit(array $body, bool $create = false, ?int $draftId = null): PortalRequestResult
    {
        $request = [
            'agent_ref' => (string) $this->account->user_id,
            'portal' => 'ssge',
            'op' => $body['op'],
            'expect_login' => $this->account->login,
            'request_key' => $this->keyPrefix.'-'.(++$this->sequence),
        ] + $body;
        try {
            return $this->api->submit($request);
        } catch (CollectorApiException $e) {
            if ($create && self::mayBeQueued($e)) {
                try {
                    return $this->api->submit($request);
                } catch (CollectorApiException $again) {
                    if (self::mayBeQueued($again)) {
                        throw $this->createUnknown($draftId);
                    }
                    $e = $again;
                }
            }

            throw match ($e->errorCode) {
                'collector_too_old' => $this->keyed(PortalUnavailable::class, 'collector_too_old'),
                'not_bound' => $this->keyed(PortalUnavailable::class, 'collector_not_bound'),
                'unavailable', 'too_many_requests', 'http_429' => $this->keyed(PortalUnavailable::class, 'collector_api_unavailable'),
                // portal_access_denied, request_key_reused, portal_unsupported, 422: ошибка настройки или кода.
                default => $this->keyed(PortalException::class, 'collector_request_refused'),
            };
        }
    }

    /**
     * Сбой при опросе — запрос уже стоит. При постановке: нет связи или 5xx — мог встать; 429 и отказ по существу
     * (409/403/422) — сайт отказал до постановки.
     */
    private static function mayBeQueued(CollectorApiException $e): bool
    {
        return $e->queued || $e->httpStatus === 0 || $e->httpStatus >= 500;
    }

    private function createUnknown(?int $draftId): PortalOutcomeUnknown
    {
        $key = 'gshome.portals.errors.collector_lost_create';

        return (new PortalOutcomeUnknown(PortalError::text($key, [], 'ru'), $draftId === null ? null : (string) $draftId))->withKey($key);
    }

    private function pushCredentials(): void
    {
        $password = $this->account->readablePassword();
        if ($password === null) {
            throw $this->keyed(PortalAuthFailed::class, 'auth_failed'); // сменился ключ шифрования: ввести пароль заново
        }
        try {
            $this->api->putCredentials($this->account->user_id, 'ssge', $this->account->login, $password, $this->account->collectorVersion());
        } catch (CollectorApiException $e) {
            if ($e->errorCode === 'not_bound') {
                throw $this->keyed(PortalUnavailable::class, 'collector_not_bound');
            }

            throw $this->keyed(PortalUnavailable::class, 'collector_api_unavailable');
        }
    }

    private function outcome(PortalRequestResult $result, bool $create, ?int $draftId): PortalRequestResult
    {
        if ($result->status === 'done') {
            return $result;
        }
        // unknown — ушло и пропало. Не финал и после последнего опроса: публикацию сборщик ещё может взять
        // (queued) или уже отправил (leased/sent) — «исход неизвестен»; прочее в очереди — «не на связи».
        if ($result->status === 'unknown' || (! $result->isFinal() && ($create || $result->status !== 'queued'))) {
            if ($create) {
                throw $this->createUnknown($draftId);
            }

            throw $this->keyed(PortalUnavailable::class, 'collector_lost');
        }
        $code = $result->isFinal() ? ($result->errorCode ?? 'collector_offline') : 'collector_offline';

        throw match (true) {
            $code === 'auth_failed' => $this->keyed(PortalAuthFailed::class, 'auth_failed'),
            $code === 'collector_offline' => $this->keyed(PortalUnavailable::class, 'collector_offline'),
            $code === 'not_bound' => $this->keyed(PortalUnavailable::class, 'collector_not_bound'),
            $code === 'login_mismatch' => $this->keyed(PortalUnavailable::class, 'collector_login_mismatch'),
            $code === 'needs_human' => $this->keyed(PortalUnavailable::class, 'ssge_needs_human'),
            $code === 'login_limit' => $this->keyed(PortalUnavailable::class, 'ssge_login_limit'),
            $code === 'challenge' => $this->keyed(PortalUnavailable::class, 'ssge_challenge'),
            $code === 'unavailable' => $this->keyed(PortalUnavailable::class, 'unavailable'),
            str_starts_with($code, 'photo_') => $this->keyed(PortalRejected::class, 'collector_photo'), // коды фото сайт может добавлять: текст один
            default => $this->keyed(PortalException::class, 'collector_request_refused'),
        };
    }

    /** @param  class-string<PortalException>  $class */
    private function keyed(string $class, string $code): PortalException
    {
        $key = 'gshome.portals.errors.'.$code;

        return (new $class(PortalError::text($key, ['portal' => 'ss.ge'], 'ru')))->withKey($key, ['portal' => 'ss.ge']);
    }
}
