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
 */
#[Fillable(['listing_pin_id', 'user_id', 'portal_account_id', 'portal', 'status', 'external_id', 'external_url', 'contact_name', 'contact_phone', 'payload', 'response', 'error', 'published_at', 'expires_at'])]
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
