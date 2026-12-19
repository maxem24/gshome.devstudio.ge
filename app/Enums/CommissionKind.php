<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/** Как посчитана комиссия в договоре с собственником. */
enum CommissionKind: string implements HasLabel
{
    case Percent = 'percent';
    case Fixed = 'fixed';
    case PercentMonths = 'percent_months';
    case Other = 'other';

    /** Состояние Select по этому enum приходит то строкой, то самим enum: значение для сравнений. */
    public static function valueOf(mixed $state): ?string
    {
        return $state instanceof self ? $state->value : (is_string($state) ? $state : null);
    }

    public function getLabel(): string
    {
        return __('gshome.crm.pins.commission_kind.'.$this->value);
    }
}
