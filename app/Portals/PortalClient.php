<?php

namespace App\Portals;

use App\Portals\Exceptions\PortalException;

interface PortalClient
{
    public function portal(): Portal;

    /**
     * Создать объявление; вернуть ссылку на него.
     *
     * @throws PortalException
     */
    public function publish(ListingDraft $draft): PublishedRef;

    /** @throws PortalException */
    public function update(string $externalId, ListingDraft $draft): void;

    /** @throws PortalException */
    public function remove(string $externalId): void;

    /**
     * Вход и лёгкий запрос; без побочных эффектов.
     *
     * @throws PortalException PortalAuthFailed — логин/пароль не приняты, PortalUnavailable — портал недоступен
     */
    public function verify(): void;

    /** verify() без исключений: false при любой ошибке. */
    public function health(): bool;
}
