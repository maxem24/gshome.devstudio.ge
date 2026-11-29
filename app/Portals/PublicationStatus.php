<?php

namespace App\Portals;

/** Состояние публикации на портале; значения хранятся в portal_publications.status. */
enum PublicationStatus: string
{
    case Queued = 'queued';
    case Publishing = 'publishing';
    case Published = 'published';
    /** Запрос публикации ушёл без ответа (PortalOutcomeUnknown): объявление могло появиться, проверяет человек. */
    case Unknown = 'unknown';
    case Failed = 'failed';
    case Removed = 'removed';

    /**
     * Занимает место: повторная публикация на тот же портал запрещена (совпадает с частичным индексом
     * portal_publications_active). Unknown тоже: иначе повтор мог бы дать дубль.
     */
    public function isActive(): bool
    {
        return in_array($this, [self::Queued, self::Publishing, self::Published, self::Unknown], true);
    }
}
