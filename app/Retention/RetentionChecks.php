<?php

namespace App\Retention;

use App\Access\OrgAccess;
use App\Crm\Exceptions\CrmForbidden;
use App\Crm\Journal;
use App\Enums\ClientTag;
use App\Models\Client;
use App\Models\ListingObject;
use App\Models\ListingPin;
use App\Models\RetentionCheck;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Вопрос о сроке хранения: задать, принять ответ, закрыть. Ничего не удаляет: «сдано» и молчание только записываются,
 * а isCandidate() отвечает, что было бы удалено (этап 1, спека 2026-12-21-data-retention-design).
 *
 * Блокировки: запись (объект → участие или клиент), затем вопрос.
 */
final class RetentionChecks
{
    public const STILL = 'still';

    public const SNOOZE = 'snooze';

    public const GONE = 'gone';

    /** Клиент без метки: ответ — сама метка, и срок начинается заново. */
    public const TAGS = [ClientTag::Tenant->value, ClientTag::Buyer->value];

    public const ANSWERS = [self::STILL, self::SNOOZE, self::GONE, ...self::TAGS];

    public function __construct(private readonly RetentionPolicy $policy) {}

    /** Задать вопрос. null — рано, вопрос уже есть, записи нет или сайт не дал свежего ответа. */
    public function open(ListingPin|Client $record): ?RetentionCheck
    {
        return DB::transaction(function () use ($record): ?RetentionCheck {
            if (! RetentionMode::holdAsk()) {
                return null;
            }
            $fresh = $this->lock($record);
            if ($fresh === null || $this->openQuery($fresh)->exists()) {
                return null;
            }
            $due = $this->policy->dueAt($fresh, RetentionMode::askedSince());
            if ($due === null || $due->isFuture()) {
                return null;
            }
            $site = null;
            if ($fresh instanceof ListingPin && ($site = $this->freshSite($fresh->object)) === null) {
                return null;
            }

            $now = CarbonImmutable::now(config('crm.timezone'));
            $protections = $this->policy->protections($fresh);
            $check = RetentionCheck::query()->create([
                'subject_type' => RetentionCheck::typeOf($fresh),
                'subject_id' => $fresh->id,
                'status' => RetentionCheck::WAITING,
                'site_state' => $site,
                'needs_tag' => $fresh instanceof Client && $this->policy->needsTag($fresh),
                'protections' => $protections,
                'snoozes' => 0,
                'asked_at' => $now,
                'answer_by' => $now->addDays(2)->endOfDay(),
            ]);
            // Объект со сделкой, показом или живым объявлением агент не должен терять из виду.
            if ($fresh instanceof ListingPin && $protections === []) {
                $fresh->forceFill(['review_since' => $now])->save();
            }
            Journal::record(Journal::RETENTION_ASKED, $fresh, ['retention_check_id' => $check->id, 'site' => $site?->value]);

            return $check;
        });
    }

    /**
     * @throws RetentionClosed вопрос закрыт или записи больше нет
     * @throws CrmForbidden отвечать не этому человеку или откладывать больше нельзя
     */
    public function answer(RetentionCheck $check, string $answer, User $by): void
    {
        if (! in_array($answer, self::ANSWERS, true)) {
            throw new InvalidArgumentException("Unknown answer: {$answer}.");
        }

        DB::transaction(function () use ($check, $answer, $by): void {
            $record = $check->record();
            $record = $record === null ? null : $this->lock($record);
            $locked = RetentionCheck::query()->whereKey($check->id)->lockForUpdate()->first();
            if ($record === null || $locked === null || $locked->status === RetentionCheck::CLOSED) {
                throw new RetentionClosed;
            }
            if (! $this->canAnswer($locked, $by) || ($answer === self::SNOOZE && ! $this->canSnooze($locked, $by))) {
                throw new CrmForbidden('This question is not for this user.');
            }

            if ($answer === self::STILL && $locked->needs_tag) {
                throw new RetentionClosed; // без метки «ещё ищет» не ответ
            }
            if (in_array($answer, self::TAGS, true)) {
                if (! $locked->needs_tag || ! $record instanceof Client) {
                    throw new RetentionClosed;
                }
                $record->update(['tags' => array_values(array_unique([...($record->tags ?? []), $answer]))]);
            }

            $now = CarbonImmutable::now(config('crm.timezone'));
            Journal::record(Journal::RETENTION_ANSWERED, $record, ['retention_check_id' => $locked->id, 'answer' => $answer], $by);
            if ($answer === self::SNOOZE) {
                $locked->update([
                    'snoozes' => $locked->snoozes + 1,
                    'snoozed_on' => $now->toDateString(),
                    'answer_by' => $now->addDay()->endOfDay()->max($locked->answer_by),
                ]);

                return;
            }
            if ($answer === self::GONE) {
                $locked->update(['status' => RetentionCheck::GONE, 'answered_by' => $by->id, 'answered_at' => $now]);

                return;
            }
            $locked->update(['answered_by' => $by->id, 'answered_at' => $now]);
            self::close($locked, self::STILL);
            RetentionClock::touch($record, null, $now); // ответил тимлид — клиент всё равно остаётся за агентом
        });
        $check->refresh();
    }

    public function canAnswer(RetentionCheck $check, User $by): bool
    {
        $record = $check->status === RetentionCheck::CLOSED ? null : $check->record();

        return $record !== null && RetentionRecipients::responsible($record)
            ->contains(fn (User $u): bool => $u->id === $by->id || OrgAccess::canSee($by, $u));
    }

    /** Не чаще раза в день и не больше трёх раз: дальше решает тимлид — «актуально» или «сдано». */
    public function canSnooze(RetentionCheck $check, User $by): bool
    {
        return $check->status === RetentionCheck::WAITING
            && $check->snoozes < (int) config('retention.max_snoozes')
            && $check->snoozed_on?->toDateString() !== now(config('crm.timezone'))->toDateString()
            && $this->canAnswer($check, $by);
    }

    /** С записью поработали: вопрос снят, объект возвращается. Зовёт RetentionClock на каждое действие человека. */
    public static function onActivity(string $type, int $id, CarbonInterface $at): void
    {
        RetentionCheck::query()->open()->where('subject_type', $type)->where('subject_id', $id)
            ->where('asked_at', '<=', $at->toIso8601String())
            ->get()->each(fn (RetentionCheck $check) => self::close($check, 'activity'));
    }

    /** Участие сняли, объект закрыли или клиента убрали в архив — спрашивать больше не о чем. */
    public function closeObsolete(): int
    {
        return RetentionCheck::query()->open()->get()
            ->filter(fn (RetentionCheck $check): bool => $check->record() === null)
            ->each(fn (RetentionCheck $check) => self::close($check, 'obsolete'))
            ->count();
    }

    /** Пока ждали ответа, объявление обновили на сайте — срок начался заново. Ответ «сдан» обновление не отменяет. */
    public function closeRestarted(): int
    {
        $since = RetentionMode::askedSince();

        return RetentionCheck::query()->unanswered()->where('subject_type', RetentionCheck::PIN)->get()
            ->filter(fn (RetentionCheck $check): bool => ($record = $check->record()) !== null && $this->policy->dueAt($record, $since)?->isFuture() === true)
            ->each(fn (RetentionCheck $check) => self::close($check, 'site_updated'))
            ->count();
    }

    /** Вопросы выключили. */
    public static function closeAll(): void
    {
        RetentionCheck::query()->open()->get()->each(fn (RetentionCheck $check) => self::close($check, 'paused'));
    }

    /** Время на ответ вышло. @return int сколько вопросов остались без ответа */
    public function expireDue(): int
    {
        $ids = RetentionCheck::query()->where('status', RetentionCheck::WAITING)
            ->where('answer_by', '<', now()->toIso8601String())->pluck('id');
        $done = 0;
        foreach ($ids as $id) {
            $done += DB::transaction(function () use ($id): int {
                $check = RetentionCheck::query()->whereKey($id)->lockForUpdate()->first();
                if ($check === null || $check->status !== RetentionCheck::WAITING || ! $check->answer_by->isPast()) {
                    return 0;
                }
                $check->update(['status' => RetentionCheck::EXPIRED]);
                Journal::record(Journal::RETENTION_EXPIRED, $check->record(), ['retention_check_id' => $check->id]);

                return 1;
            });
        }

        return $done;
    }

    /**
     * Было бы удалено: ответили «сдано / нашёл» или промолчали о клиенте либо о снятом с сайтов объекте.
     * Защита смотрится сейчас, а не на момент вопроса.
     *
     * @phpstan-impure
     */
    public function isCandidate(RetentionCheck $check): bool
    {
        $record = in_array($check->status, [RetentionCheck::GONE, RetentionCheck::EXPIRED], true) ? $check->record() : null;
        if ($record === null || $this->policy->protections($record) !== []) {
            return false;
        }
        if ($check->status === RetentionCheck::GONE) {
            return true;
        }
        if ($check->snoozes >= (int) config('retention.max_snoozes')) {
            return false; // откладывали до предела: решает тимлид, а не молчание
        }

        return $record instanceof ListingPin
            ? $record->object?->site_state === SiteState::Removed
            : ! $this->policy->needsTag($record);
    }

    private static function close(RetentionCheck $check, string $reason): void
    {
        $check->update(['status' => RetentionCheck::CLOSED, 'closed_reason' => $reason]);
        if ($check->subject_type === RetentionCheck::PIN) {
            ListingPin::withTrashed()->whereKey($check->subject_id)->toBase()->update(['review_since' => null]);
        }
    }

    /** @return Builder<RetentionCheck> */
    private function openQuery(ListingPin|Client $record): Builder
    {
        return RetentionCheck::query()->open()->where('subject_type', RetentionCheck::typeOf($record))->where('subject_id', $record->id);
    }

    private function freshSite(?ListingObject $object): ?SiteState
    {
        $checked = $object?->site_checked_at;

        return $checked !== null && $checked->greaterThanOrEqualTo(now()->subHours((int) config('retention.site_fresh_hours')))
            ? $object->site_state
            : null;
    }

    private function lock(ListingPin|Client $record): ListingPin|Client|null
    {
        if ($record instanceof Client) {
            return Client::query()->whereKey($record->id)->lockForUpdate()->first();
        }
        $object = ListingObject::query()->whereKey($record->object_id)->lockForUpdate()->first();
        $pin = $object === null || ! $object->isOpen() ? null
            : ListingPin::query()->whereKey($record->id)->where('object_id', $object->id)->where('status', ListingPin::ACTIVE)->lockForUpdate()->first();

        return $pin?->setRelation('object', $object);
    }
}
