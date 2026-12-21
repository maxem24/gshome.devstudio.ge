<?php

namespace App\Models;

use App\Retention\SiteState;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Вопрос «ещё актуально?» об участии в объекте или о клиенте. Незакрытый на запись — один.
 *
 * @property int $id
 * @property string $subject_type pin|client
 * @property int $subject_id
 * @property string $status waiting — ждём ответа; gone — «сдано / нашёл»; expired — промолчали; closed — вопроса больше нет
 * @property ?SiteState $site_state что было на сайтах, когда спросили
 * @property bool $needs_tag
 * @property list<string> $protections что защищало, когда спросили
 * @property int $snoozes
 * @property ?Carbon $snoozed_on
 * @property Carbon $asked_at
 * @property Carbon $answer_by
 * @property ?int $answered_by
 * @property ?Carbon $answered_at
 * @property ?string $closed_reason still|activity|obsolete|site_updated|paused
 */
class RetentionCheck extends Model
{
    public const WAITING = 'waiting';

    public const GONE = 'gone';

    public const EXPIRED = 'expired';

    public const CLOSED = 'closed';

    public const PIN = 'pin';

    public const CLIENT = 'client';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'subject_id' => 'integer',
            'site_state' => SiteState::class,
            'needs_tag' => 'boolean',
            'protections' => 'array',
            'snoozes' => 'integer',
            'snoozed_on' => 'date',
            'asked_at' => 'datetime',
            'answer_by' => 'datetime',
            'answered_by' => 'integer',
            'answered_at' => 'datetime',
        ];
    }

    public static function typeOf(ListingPin|Client $record): string
    {
        return $record instanceof ListingPin ? self::PIN : self::CLIENT;
    }

    /** Живая запись, о которой вопрос; null — участие закрыто, клиент в архиве или записи нет. */
    public function record(): ListingPin|Client|null
    {
        return $this->subject_type === self::PIN
            ? ListingPin::query()->where('status', ListingPin::ACTIVE)->find($this->subject_id)
            : Client::query()->find($this->subject_id);
    }

    /** @param  Builder<RetentionCheck>  $query */
    public function scopeOpen(Builder $query): void
    {
        $query->where('status', '<>', self::CLOSED);
    }

    /** Ответа ещё нет: ждём или промолчали. @param  Builder<RetentionCheck>  $query */
    public function scopeUnanswered(Builder $query): void
    {
        $query->whereIn('status', [self::WAITING, self::EXPIRED]);
    }
}
