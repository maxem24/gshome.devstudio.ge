<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Строка учёта исходящего сообщения Telegram. Без текста: только то, из чего его пересобирают при отправке.
 */
#[Fillable(['kind', 'user_id', 'company_id', 'chat_id', 'notification_type', 'notification_payload', 'activity_id', 'message_id', 'status', 'error', 'api_failures', 'sent_at'])]
class TelegramMessage extends Model
{
    public const KIND_PERSONAL = 'personal';

    public const KIND_COMPANY = 'company';

    public const KIND_TEST = 'test';

    public const PENDING = 'pending';

    public const SENT = 'sent';

    public const FAILED = 'failed';

    public const SKIPPED = 'skipped';

    protected $attributes = ['status' => self::PENDING, 'api_failures' => 0];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Company, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'company_id' => 'integer',
            'chat_id' => 'integer',
            'activity_id' => 'integer',
            'message_id' => 'integer',
            'api_failures' => 'integer',
            'notification_payload' => 'array',
            'sent_at' => 'datetime',
        ];
    }
}
