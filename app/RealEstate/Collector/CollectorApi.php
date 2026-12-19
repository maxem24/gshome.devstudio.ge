<?php

namespace App\RealEstate\Collector;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * API порталов Real Estate (docs/RealEstate/16_API_порталы.md): связка агента со сборщиком, учётки порталов,
 * запросы к порталу руками сборщика. Ответы без обёртки data. Автоповторов нет: повторять решает вызывающий.
 * agent_ref — id пользователя GS Home строкой.
 */
class CollectorApi
{
    /** Сколько сервер держит long-poll. */
    public const WAIT = 50;

    /** Запас после deadline_at: просрочку сервер закрывает раз в минуту или при опросе. */
    private const GRACE_SECONDS = 15;

    /** Короткие запросы (связка, коды, учётки) идут и из рендера страниц: долго ждать их нельзя. */
    private const SHORT_TIMEOUT = 5;

    /** Предохранитель от сервера, который не закрывает запрос: 40 опросов по 50 с — больше любого срока статуса. */
    private const MAX_POLLS = 40;

    /** @return array{code: string, expires_at: CarbonImmutable} */
    public function issueCode(User $agent): array
    {
        $json = $this->checked($this->call(fn (PendingRequest $h) => $h->post('collector-bindings/codes', [
            'agent_ref' => (string) $agent->id,
            'agent_name' => mb_substr((string) $agent->name, 0, 120),
        ])))->json();

        return ['code' => (string) ($json['code'] ?? ''), 'expires_at' => CarbonImmutable::parse((string) ($json['expires_at'] ?? 'now'))];
    }

    public function binding(User $agent): BindingStatus
    {
        $json = $this->checked($this->call(fn (PendingRequest $h) => $h->get('collector-bindings/'.$agent->id)))->json();

        return BindingStatus::fromJson(is_array($json) ? $json : []);
    }

    public function unbind(User $agent): void
    {
        $this->checked($this->call(fn (PendingRequest $h) => $h->delete('collector-bindings/'.$agent->id)));
    }

    public function putCredentials(int $userId, string $portal, string $login, #[\SensitiveParameter] string $password, int $version): void
    {
        $this->checked($this->call(fn (PendingRequest $h) => $h->put("collector-bindings/{$userId}/credentials", [
            'portal' => $portal, 'login' => $login, 'password' => $password, 'version' => $version,
        ])));
    }

    public function clearCredentials(int $userId, string $portal): void
    {
        $this->checked($this->call(fn (PendingRequest $h) => $h->put("collector-bindings/{$userId}/credentials", [
            'portal' => $portal, 'clear' => true,
        ])));
    }

    /**
     * Поставить запрос и ждать итог: long-poll POST, затем GET ?wait=50, пока статус не финальный и не прошёл
     * deadline_at (+ запас). Возвращает последнюю запись — возможно, не финальную.
     *
     * @param  array<string, mixed>  $request
     */
    public function submit(array $request): PortalRequestResult
    {
        $result = $this->result($this->checked($this->call(fn (PendingRequest $h) => $h->post('portal-requests', $request), true)));

        for ($polls = 0; $polls < self::MAX_POLLS && ! $result->isFinal() && ! $this->pastDeadline($result); $polls++) {
            $result = $this->poll($result->id, self::WAIT);
        }
        // Просроченные сайт закрывает раз в минуту или по опросу: последний опрос без ожидания — чтобы он закрыл.
        if (! $result->isFinal()) {
            $result = $this->poll($result->id, 0);
        }

        return $result;
    }

    /** Опрос поставленного запроса; сбой помечаем queued — запрос на сайте есть и может выполниться. */
    private function poll(string $id, int $wait): PortalRequestResult
    {
        try {
            return $this->result($this->checked($this->call(
                fn (PendingRequest $h) => $h->get('portal-requests/'.rawurlencode($id), ['wait' => $wait]),
                true,
            )));
        } catch (CollectorApiException $e) {
            throw new CollectorApiException($e->errorCode, $e->httpStatus, queued: true);
        }
    }

    private function pastDeadline(PortalRequestResult $result): bool
    {
        return $result->deadlineAt === null
            || now()->greaterThan(CarbonImmutable::parse($result->deadlineAt)->addSeconds(self::GRACE_SECONDS));
    }

    private function result(Response $response): PortalRequestResult
    {
        $json = $response->json();

        return PortalRequestResult::fromJson(is_array($json) ? $json : []);
    }

    /** @param  callable(PendingRequest): Response  $call */
    private function call(callable $call, bool $long = false): Response
    {
        try {
            return $call(Http::baseUrl((string) config('services.real_estate.url'))
                ->withToken((string) config('services.real_estate.key'))
                ->acceptJson()->asJson()
                ->connectTimeout(5)
                ->timeout($long ? self::WAIT + 10 : self::SHORT_TIMEOUT));
        } catch (ConnectionException) {
            throw new CollectorApiException('unavailable', 0);
        }
    }

    private function checked(Response $response): Response
    {
        if ($response->successful()) {
            return $response;
        }
        $code = $response->json('error.code');

        throw new CollectorApiException(is_string($code) && $code !== '' ? $code : ($response->serverError() ? 'unavailable' : 'http_'.$response->status()), $response->status());
    }
}
