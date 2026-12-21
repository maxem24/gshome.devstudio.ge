<?php

namespace App\Portals;

use App\Portals\Exceptions\PortalException;
use Closure;

interface PortalClient
{
    public function portal(): Portal;

    /**
     * Создать объявление; вернуть ссылку на него.
     *
     * @param  ?Closure(): void  $beforeCreate  как у publishDraft: прямо перед неидемпотентным запросом публикации
     *
     * @throws PortalException
     */
    public function publish(ListingDraft $draft, ?Closure $beforeCreate = null): PublishedRef;

    /**
     * Создать или обновить черновик на портале (не публикует); вернуть id черновика.
     * $onCreated — id нового черновика сразу после создания (до фото), null — его удалили после сбоя:
     * при обрыве посреди фото строка помнит свой черновик и не принимает его за чужой.
     *
     * @param  ?Closure(?string): void  $onCreated
     *
     * @throws PortalException
     */
    public function saveDraft(ListingDraft $draft, ?string $draftId, ?Closure $onCreated = null): string;

    /** @throws PortalException */
    public function deleteDraft(string $draftId): void;

    /**
     * Опубликовать черновик; черновик на портале после успеха удаляется (если портал сам не убирает).
     * При ошибке публикации черновик остаётся.
     *
     * @param  ?Closure(): void  $beforeCreate  вызывается прямо перед неидемпотентным запросом публикации (после входа
     *                                          и фото); исключение из него — запрос не уходит
     *
     * @throws PortalException
     */
    public function publishDraft(string $draftId, ListingDraft $draft, ?Closure $beforeCreate = null): PublishedRef;

    /**
     * Прочитать опубликованное объявление в полях ListingDraft.
     *
     * @throws PortalException
     */
    public function fetch(string $externalId): PortalListing;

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
