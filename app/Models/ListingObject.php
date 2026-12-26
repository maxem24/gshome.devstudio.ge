<?php

namespace App\Models;

use App\Enums\Direction;
use App\Retention\SiteState;
use Database\Factories\ListingObjectFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Объект: общая карточка группы дублей, в которой работают несколько агентов (участия — ListingPin).
 *
 * @property int $id
 * @property string $object_key «c:{cluster_id}» или «l:{listing_id}»
 * @property int $listing_id
 * @property ?int $cluster_id
 * @property Direction $direction
 * @property string $status
 * @property ?string $closed_reason won|rented_elsewhere|fake|abandoned|merged_into
 * @property ?Carbon $closed_at
 * @property ?int $closed_by
 * @property ?int $won_deal_id
 * @property ?int $merged_into_id
 * @property ?string $price_usd снимок объявления
 * @property ?string $price_gel
 * @property ?int $rooms
 * @property ?int $subdistrict_id
 * @property ?int $district_id
 * @property ?string $title
 * @property ?Carbon $snapshot_at
 * @property ?Carbon $probation_until испытательный срок эксклюзива до (решение 17.12.2026)
 * @property ?int $probation_deal_id сделка аренды, с которой он начался
 * @property ?Carbon $exclusive_at
 * @property ?int $exclusive_by
 * @property ?string $source снимок исходного объявления: myhome_ge|ss_ge
 * @property ?string $external_id номер исходного объявления на портале
 * @property ?string $source_url
 * @property ?string $address адрес исходного объявления — не правится
 * @property ?string $owner_phone
 * @property ?bool $from_owner объявление (или его копия) — от собственника; null — снимка ещё нет
 * @property ?Carbon $site_updated_at самое свежее обновление среди копий на сайтах
 * @property ?SiteState $site_state последний ответ проверки на сайтах
 * @property ?Carbon $site_checked_at когда проверка дала ответ
 * @property ?Carbon $site_attempted_at когда проверяли последний раз, с любым исходом
 */
#[Fillable(['object_key', 'listing_id', 'cluster_id', 'direction', 'status', 'closed_reason', 'closed_at', 'closed_by', 'won_deal_id', 'merged_into_id', 'price_usd', 'price_gel', 'rooms', 'subdistrict_id', 'district_id', 'title', 'snapshot_at', 'exclusive_at', 'exclusive_by', 'source', 'external_id', 'source_url', 'address', 'owner_phone', 'from_owner'])]
class ListingObject extends Model
{
    /** @use HasFactory<ListingObjectFactory> */
    use HasFactory;

    public const OPEN = 'open';

    public const CLOSED = 'closed';

    protected function casts(): array
    {
        return [
            'listing_id' => 'integer',
            'cluster_id' => 'integer',
            'direction' => Direction::class,
            'closed_at' => 'datetime',
            'closed_by' => 'integer',
            'won_deal_id' => 'integer',
            'merged_into_id' => 'integer',
            'price_usd' => 'decimal:2',
            'price_gel' => 'decimal:2',
            'rooms' => 'integer',
            'subdistrict_id' => 'integer',
            'district_id' => 'integer',
            'snapshot_at' => 'datetime',
            'from_owner' => 'boolean',
            'exclusive_at' => 'datetime',
            'exclusive_by' => 'integer',
            'probation_until' => 'date',
            'probation_deal_id' => 'integer',
            'site_updated_at' => 'datetime',
            'site_state' => SiteState::class,
            'site_checked_at' => 'datetime',
            'site_attempted_at' => 'datetime',
        ];
    }

    /** @return HasMany<ListingPin, $this> */
    public function pins(): HasMany
    {
        return $this->hasMany(ListingPin::class, 'object_id');
    }

    /** @return HasMany<ListingPin, $this> */
    public function activePins(): HasMany
    {
        return $this->pins()->where('status', ListingPin::ACTIVE);
    }

    public function isOpen(): bool
    {
        return $this->status === self::OPEN;
    }
}
