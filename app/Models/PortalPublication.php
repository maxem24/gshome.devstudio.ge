<?php

namespace App\Models;

use App\Portals\Portal;
use App\Portals\PublicationStatus;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Публикация участия агента на портале. Меняется только через App\Portals\Publications.
 *
 * @property int $listing_pin_id
 * @property int $user_id
 * @property ?int $portal_account_id
 * @property Portal $portal
 * @property PublicationStatus $status
 * @property ?string $external_id
 * @property ?string $external_url
 * @property string $contact_name
 * @property string $contact_phone
 * @property array<string, mixed> $payload
 * @property ?array<string, mixed> $response
 * @property ?string $error текст ошибки по-русски (журнал, логи); показывать — через App\Portals\PortalError
 * @property ?array{key: string, params: array<string, mixed>} $error_code ключ перевода известного отказа; null — error свободный текст
 * @property ?Carbon $published_at
 * @property ?Carbon $sheet_row_at строка записана в Google-таблицу компании
 * @property ?string $sheet_error
 * @property ?Carbon $expires_at
 * @property ?string $draft_id id черновика на портале
 * @property ?string $external_number номер объявления на портале
 * @property ?array<string, mixed> $portal_state последнее прочитанное с портала
 * @property ?Carbon $synced_at
 * @property ?array<string, array{ours: mixed, portal: mixed}> $diff
 * @property ?Carbon $ours_changed_at наша копия правлена и не отправлена на портал
 * @property ?string $action что выполняется сейчас: save_draft, publish, collect (сбор полной информации перед публикацией), pull, push, delete_draft
 * @property ?string $stage шаг публикации для шкалы хода: collect, queued, photos, create, pay; после ошибки — где упало
 * @property ?string $account_login логин учётки при создании или сохранении строки; null — неизвестен (старые строки)
 */
#[Fillable(['listing_pin_id', 'user_id', 'portal_account_id', 'portal', 'status', 'external_id', 'external_url', 'contact_name', 'contact_phone', 'payload', 'response', 'error', 'published_at', 'expires_at', 'draft_id', 'external_number', 'portal_state', 'synced_at', 'diff', 'action', 'ours_changed_at', 'account_login', 'error_code', 'sheet_row_at', 'sheet_error', 'stage'])]
class PortalPublication extends Model
{
    use SoftDeletes;

    protected function casts(): array
    {
        return [
            'listing_pin_id' => 'integer',
            'user_id' => 'integer',
            'portal_account_id' => 'integer',
            'portal' => Portal::class,
            'status' => PublicationStatus::class,
            'payload' => 'array',
            'response' => 'array',
            'published_at' => 'datetime',
            'sheet_row_at' => 'datetime',
            'expires_at' => 'datetime',
            'portal_state' => 'array',
            'diff' => 'array',
            'synced_at' => 'datetime',
            'ours_changed_at' => 'datetime',
            'error_code' => 'array',
        ];
    }

    /**
     * error и error_code — пара: новый текст ошибки без своего кода (или снятая ошибка) стирает прежний код,
     * иначе карточка показала бы старый отказ вместо нового. Код ставят вместе с текстом (Publications::actionFailed).
     */
    protected static function booted(): void
    {
        static::saving(function (PortalPublication $publication): void {
            if ($publication->isDirty('error') && ! $publication->isDirty('error_code')) {
                $publication->error_code = null;
            }
        });
    }

    /**
     * Сбор полной информации (action = collect) не обновляет строку, пока ждёт: если его цепочка заданий потерялась,
     * строка висела бы занятой навсегда. Старше потолка задания (PublishAfterRefresh::CAP_SECONDS) с запасом —
     * зависла: её можно снова занять, карточка её не показывает «собираем…».
     */
    public const STALE_COLLECT_SECONDS = 1200;

    public const STAGE_COLLECT = 'collect';

    public const STAGE_QUEUED = 'queued';

    public const STAGE_PHOTOS = 'photos';

    public const STAGE_CREATE = 'create';

    public const STAGE_PAY = 'pay';

    /** Строка занята заданием (кроме зависшего сбора). */
    public function isBusy(): bool
    {
        if ($this->action === null) {
            return false;
        }

        return ! ($this->action === 'collect' && $this->updated_at !== null && $this->updated_at->lt(now()->subSeconds(self::STALE_COLLECT_SECONDS)));
    }

    /**
     * Строки, которые свободны для действия: action пуст или сбор завис (isBusy()).
     *
     * @param  Builder<PortalPublication>  $query
     * @return Builder<PortalPublication>
     */
    public static function whereIdle(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereNull('action')
            ->orWhere(fn (Builder $q) => $q->where('action', 'collect')->where('updated_at', '<', now()->subSeconds(self::STALE_COLLECT_SECONDS))));
    }

    /** @return BelongsTo<ListingPin, $this> */
    public function pin(): BelongsTo
    {
        return $this->belongsTo(ListingPin::class, 'listing_pin_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<PortalAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(PortalAccount::class, 'portal_account_id')->withTrashed();
    }
}
