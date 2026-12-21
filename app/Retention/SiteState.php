<?php

namespace App\Retention;

use App\RealEstate\ListingRefresh;
use App\RealEstate\ListingRefreshItem;

/** Что ответила проверка объекта на сайтах. Unknown — не «снято»: ничего не меняем и проверяем позже. */
enum SiteState: string
{
    case Active = 'active';
    case Removed = 'removed';
    case Unknown = 'unknown';

    /**
     * «Снято» — только полный ответ: проверка закончена, список копий не обрезан, каждая копия проверена и снята.
     * Хоть одна копия активна — объект активен. Всё остальное — неизвестно.
     */
    public static function fromRefresh(ListingRefresh $refresh): self
    {
        $unchecked = array_filter($refresh->items, fn (ListingRefreshItem $i): bool => in_array($i->outcome, ['pending', 'failed'], true));
        if ($refresh->status !== 'done' || $unchecked !== [] || $refresh->items === []) {
            return self::Unknown;
        }
        $statuses = array_map(fn (ListingRefreshItem $i): string => $i->status, $refresh->items);
        $statuses[] = $refresh->listing['status'] ?? null;

        return match (true) {
            in_array('active', $statuses, true) => self::Active,
            ! $refresh->truncated && array_unique($statuses) === ['inactive'] => self::Removed,
            default => self::Unknown,
        };
    }
}
