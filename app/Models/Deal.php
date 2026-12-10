<?php

namespace App\Models;

use App\Casts\JsonObject;
use App\Enums\DealStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\Models\Activity;

/**
 * Сделка: клиент по закреплённому объекту.
 *
 * @property int $listing_pin_id
 * @property int $client_id
 * @property int $user_id
 * @property string $stage
 * @property DealStatus $status
 * @property ?string $amount
 * @property ?string $currency
 * @property ?string $lost_reason
 * @property array<string, string|bool> $intake анкета клиента
 * @property ?string $price
 * @property ?string $price_currency
 * @property ?int $partner_user_id
 * @property ?string $partner_share
 * @property ?CarbonImmutable $lease_starts_on
 * @property ?CarbonImmutable $lease_ends_on
 * @property ?CarbonImmutable $lease_notice_for
 */
#[Fillable(['listing_pin_id', 'client_id', 'user_id', 'stage', 'status', 'amount', 'currency', 'lost_reason', 'closed_at', 'intake', 'price', 'price_currency', 'partner_user_id', 'partner_share', 'lease_starts_on', 'lease_ends_on', 'lease_notice_for'])]
class Deal extends Model
{
    use SoftDeletes;

    protected function casts(): array
    {
        return [
            'listing_pin_id' => 'integer',
            'client_id' => 'integer',
            'user_id' => 'integer',
            'partner_user_id' => 'integer',
            'intake' => JsonObject::class,
            'status' => DealStatus::class,
            'closed_at' => 'datetime',
            'lease_starts_on' => 'immutable_date',
            'lease_ends_on' => 'immutable_date',
            'lease_notice_for' => 'immutable_date',
        ];
    }

    /** @return BelongsTo<ListingPin, $this> */
    public function pin(): BelongsTo
    {
        return $this->belongsTo(ListingPin::class, 'listing_pin_id');
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** @return BelongsTo<User, $this> */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function partner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'partner_user_id');
    }

    /** @return HasMany<DealStageChange, $this> */
    public function stageChanges(): HasMany
    {
        return $this->hasMany(DealStageChange::class);
    }

    /** @return HasMany<Viewing, $this> */
    public function viewings(): HasMany
    {
        return $this->hasMany(Viewing::class);
    }

    /** @return MorphMany<Activity, $this> записи журнала про сделку */
    public function activities(): MorphMany
    {
        return $this->morphMany(Activity::class, 'subject');
    }

    public function isOpen(): bool
    {
        return $this->status === DealStatus::Open;
    }
}
