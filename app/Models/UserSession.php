<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Сессия работы в системе: от входа до выхода или пропажи сигнала (App\Presence\Presence).
 *
 * @property int $id
 * @property int $user_id
 * @property Carbon $started_at
 * @property Carbon $last_seen_at
 * @property ?Carbon $ended_at
 * @property ?string $end_reason logout|timeout
 */
#[Fillable(['user_id', 'started_at', 'last_seen_at', 'ended_at', 'end_reason'])]
class UserSession extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'last_seen_at' => 'datetime', 'ended_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<PageVisit, $this> */
    public function visits(): HasMany
    {
        return $this->hasMany(PageVisit::class);
    }
}
