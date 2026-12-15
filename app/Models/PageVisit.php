<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Страница, которую сотрудник смотрел во вкладке, и сколько.
 *
 * @property int $id
 * @property int $user_session_id
 * @property int $user_id
 * @property string $tab
 * @property string $path
 * @property string $label
 * @property Carbon $started_at
 * @property Carbon $last_seen_at
 * @property int $active_seconds
 * @property bool $idle
 */
#[Fillable(['user_session_id', 'user_id', 'tab', 'path', 'label', 'started_at', 'last_seen_at', 'active_seconds', 'idle'])]
class PageVisit extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'last_seen_at' => 'datetime', 'idle' => 'boolean', 'active_seconds' => 'integer'];
    }

    /** @return BelongsTo<UserSession, $this> */
    public function session(): BelongsTo
    {
        return $this->belongsTo(UserSession::class, 'user_session_id');
    }
}
