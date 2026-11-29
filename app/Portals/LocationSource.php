<?php

namespace App\Portals;

/** Поиск района, микрорайона и улицы в справочнике портала. Реализуют клиенты порталов. */
interface LocationSource
{
    /**
     * @return list<array{id: int, name: string}>
     *
     * @throws \Throwable портал не ответил — LocationResolver превратит это в «не нашли»
     */
    public function searchLocations(string $query): array;
}
