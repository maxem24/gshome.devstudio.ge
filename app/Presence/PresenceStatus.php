<?php

namespace App\Presence;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum PresenceStatus: string implements HasColor, HasLabel
{
    case Online = 'online';
    case Idle = 'idle';
    case Offline = 'offline';

    public function getLabel(): string
    {
        return __('gshome.activity.status.'.$this->value);
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Online => 'success',
            self::Idle => 'warning',
            self::Offline => 'gray',
        };
    }
}
