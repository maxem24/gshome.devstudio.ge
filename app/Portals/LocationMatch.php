<?php

namespace App\Portals;

/**
 * Итог поиска места в справочнике портала.
 * id задан, только когда совпадение одно; иначе окно просит агента выбрать из candidates
 * (пусто — не нашли или портал не ответил).
 */
final readonly class LocationMatch
{
    /** @param  list<array{id: int, name: string}>  $candidates */
    public function __construct(public ?int $id, public array $candidates) {}
}
