<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Одноразовый код привязки Telegram. В базе — только sha256 кода: сам код живёт в ссылке,
 * которую увидел человек. Цель — ровно одна из двух: человек или компания.
 */
#[Fillable(['code_hash', 'user_id', 'company_id', 'created_by', 'expires_at', 'used_at'])]
class TelegramLinkCode extends Model
{
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'company_id' => 'integer',
            'created_by' => 'integer',
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
        ];
    }
}
