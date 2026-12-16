<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Официальный курс НБГ: сколько лари стоит единица валюты с даты valid_on.
 *
 * @property int $id
 * @property string $currency
 * @property string $rate
 * @property Carbon $valid_on
 */
#[Fillable(['currency', 'rate', 'valid_on'])]
class ExchangeRate extends Model
{
    protected function casts(): array
    {
        return [
            'rate' => 'decimal:4',
            'valid_on' => 'date',
        ];
    }
}
