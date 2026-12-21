<?php

namespace App\Models;

use App\Crm\Archive;
use App\Enums\ClientHousing;
use App\Enums\ClientTag;
use Database\Factories\ClientFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\Models\Activity;

/**
 * @property ?Carbon $probation_until испытательный срок эксклюзива до (решение 17.12.2026)
 * @property ?int $probation_deal_id сделка аренды, с которой он начался
 * @property ?Carbon $exclusive_at эксклюзив аренды (спека 09.12.2026)
 * @property ?int $exclusive_by
 * @property ?Carbon $retention_touched_at последнее действие человека — начало срока хранения
 * @property ?int $retention_touched_by
 */
#[Fillable(['phone_e164', 'first_name', 'last_name', 'tags', 'reliability', 'created_by', 'profile', 'housing'])]
class Client extends Model
{
    /** @use HasFactory<ClientFactory> */
    use HasFactory;

    use SoftDeletes;

    protected function casts(): array
    {
        return [
            'tags' => 'array',
            'profile' => 'array',
            'housing' => ClientHousing::class,
            'exclusive_at' => 'datetime',
            'exclusive_by' => 'integer',
            'probation_until' => 'date',
            'probation_deal_id' => 'integer',
            'retention_touched_at' => 'datetime',
            'retention_touched_by' => 'integer',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasMany<Deal, $this> */
    public function deals(): HasMany
    {
        return $this->hasMany(Deal::class);
    }

    /** @return MorphMany<Activity, $this> записи журнала про клиента */
    public function activities(): MorphMany
    {
        return $this->morphMany(Activity::class, 'subject');
    }

    /** @return list<ClientTag> */
    public function tagEnums(): array
    {
        return array_map(ClientTag::from(...), $this->tags ?? []);
    }

    /** Клиент аренды: арендатор или сдающий. Только у них есть отметка «эксклюзив» (спека 09.12.2026). */
    public function isRentSide(): bool
    {
        return array_intersect([ClientTag::Tenant->value, ClientTag::Landlord->value], $this->tags ?? []) !== [];
    }

    /**
     * База клиентов общая на группу: видимость различает только архив.
     *
     * @param  Builder<Client>  $query
     */
    public function scopeVisibleTo(Builder $query, User $viewer): void
    {
        Archive::scope($query, $viewer);
    }
}
