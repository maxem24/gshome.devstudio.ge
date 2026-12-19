<?php

namespace App\Portals\SsGe;

use App\Portals\Exceptions\PortalException;

/**
 * Доставка запросов к api-gateway.ss.ge. Сервер GS Home на ss.ge не ходит (Cloudflare 403 с 13.12):
 * запрос выполняет сборщик агента (CollectorSsGeGateway). Разбор ответов — в SsGeClient.
 */
interface SsGeGateway
{
    /**
     * Войти или проверить вход под учёткой.
     *
     * @return array{login: string, profile_id: ?string}
     *
     * @throws PortalException
     */
    public function session(): array;

    /**
     * Запрос из белого списка ss.ge. Любой ответ портала (в том числе 4xx/5xx) — SsGeResponse; исключение — только
     * сбой доставки. $create — неидемпотентный create-application: потерянный итог — PortalOutcomeUnknown($draftId).
     *
     * @param  array<string, mixed>  $query
     * @param  ?array<string, mixed>  $json
     *
     * @throws PortalException
     */
    public function http(string $method, string $path, array $query = [], ?array $json = null, bool $create = false, ?int $draftId = null): SsGeResponse;

    /**
     * Фото по ссылке: сборщик скачивает его сам, перекодирует в JPEG и шлёт в RealEstate/upload-image.
     *
     * @throws PortalException
     */
    public function upload(string $photoUrl, int $applicationId): SsGeResponse;
}
