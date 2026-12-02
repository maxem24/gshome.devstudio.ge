<?php

namespace App\Portals\Exceptions;

use App\Portals\PortalError;
use RuntimeException;

/**
 * Любая ошибка работы с порталом. В тексте нет паролей, токенов и заголовков авторизации.
 *
 * Известный отказ несёт ключ перевода и параметры (withKey()): строка публикации хранит их в error_code, и текст
 * показывается на языке смотрящего (PortalError). getMessage() — по-русски, для логов и журнала. Без ключа —
 * свободный текст (например, ответ портала 422): его показываем как есть.
 */
class PortalException extends RuntimeException
{
    private ?string $langKey = null;

    /** @var array<string, mixed> */
    private array $langParams = [];

    /**
     * Известный отказ по ключу перевода; текст исключения — по-русски.
     *
     * @param  array<string, mixed>  $params  список (array) — ключи полей gshome.portals.errors.field.*
     */
    public static function because(string $key, array $params = []): self
    {
        return (new self(PortalError::text($key, $params, 'ru')))->withKey($key, $params);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return $this
     */
    public function withKey(string $key, array $params = []): static
    {
        $this->langKey = $key;
        $this->langParams = $params;

        return $this;
    }

    /** @return array{key: string, params: array<string, mixed>}|null для portal_publications.error_code */
    public function errorCode(): ?array
    {
        return $this->langKey === null ? null : ['key' => $this->langKey, 'params' => $this->langParams];
    }

    /** Текст для человека: по ключу — на его языке (по умолчанию текущий), без ключа — как есть. */
    public function userMessage(?string $locale = null): string
    {
        return PortalError::display($this->errorCode(), $this->getMessage(), $locale) ?? $this->getMessage();
    }
}
