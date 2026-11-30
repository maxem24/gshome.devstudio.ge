<?php

namespace App\Portals;

/**
 * Что вернул портал (url — null, если номер объявления ещё не известен) после создания. `response` — ответ без токенов и заголовков авторизации:
 * его можно класть в журнал и в payload.
 */
final readonly class PublishedRef
{
    /** @param  array<mixed>  $response */
    public function __construct(public string $externalId, public ?string $url, public array $response) {}
}
