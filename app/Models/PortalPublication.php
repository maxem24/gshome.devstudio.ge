<?php

namespace App\Models;

use App\Portals\Portal;
use App\Portals\PublicationStatus;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Attributes\Fillable;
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
 * @property ?string $error
 * @property ?Carbon $published_at
 * @property ?Carbon $expires_at
 * @property ?string $draft_id id черновика на портале
 * @property ?string $external_number номер объявления на портале
 * @property ?array<string, mixed> $portal_state последнее прочитанное с портала
 * @property ?Carbon $synced_at
 * @property ?array<string, array{ours: mixed, portal: mixed}> $diff
 * @property ?Carbon $ours_changed_at наша копия правлена и не отправлена на портал
 * @property ?string $action что выполняется сейчас: save_draft, publish, pull, push, delete_draft
 * @property ?int $credentials_version версия учётных данных учётки при создании или сохранении строки; null — неизвестна (старые строки)
 */
#[Fillable(['listing_pin_id', 'user_id', 'portal_account_id', 'portal', 'status', 'external_id', 'external_url', 'contact_name', 'contact_phone', 'payload', 'response', 'error', 'published_at', 'expires_at', 'draft_id', 'external_number', 'portal_state', 'synced_at', 'diff', 'action', 'ours_changed_at', 'credentials_version'])]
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
            'expires_at' => 'datetime',
            'portal_state' => 'array',
            'diff' => 'array',
            'synced_at' => 'datetime',
            'ours_changed_at' => 'datetime',
            'credentials_version' => 'integer',
        ];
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
