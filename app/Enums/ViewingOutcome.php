<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum ViewingOutcome: string implements HasLabel
{
    case Success = 'success';
    case Disliked = 'disliked';
    case AnotherMeeting = 'another_meeting';
    case Negotiating = 'negotiating';
    case NoShow = 'no_show';
    case Cancelled = 'cancelled';

    public function getLabel(): string
    {
        return __('gshome.crm.viewing_outcome.'.$this->value);
    }

    /** Показ состоялся: клиент не пришёл и отмена в «проведено» не входят. */
    public function held(): bool
    {
        return ! in_array($this, [self::NoShow, self::Cancelled], true);
    }

    /** @return list<string> */
    public static function heldValues(): array
    {
        return array_values(array_map(
            fn (self $o): string => $o->value,
            array_filter(self::cases(), fn (self $o): bool => $o->held()),
        ));
    }
}
