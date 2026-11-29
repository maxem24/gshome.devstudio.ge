<?php

namespace App\Portals;

/** Состояние публикации на портале; значения хранятся в portal_publications.status. */
enum PublicationStatus: string
{
    case Queued = 'queued';
    case Publishing = 'publishing';
    case Published = 'published';
    case Failed = 'failed';
    case Removed = 'removed';

    /** Занимает место: повторная публикация на тот же портал запрещена (совпадает с частичным индексом). */
    public function isActive(): bool
    {
        return in_array($this, [self::Queued, self::Publishing, self::Published], true);
    }
}
