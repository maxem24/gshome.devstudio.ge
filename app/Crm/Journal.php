<?php

namespace App\Crm;

use App\Models\User;
use App\Retention\RetentionClock;
use App\Telegram\CompanyFeed;
use App\Telegram\Telegram;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;
use Throwable;

/**
 * Единственная точка записи действий человека в журнал.
 * В свойства не кладём имя и телефон клиента: лента их не показывает.
 */
final class Journal
{
    public const CLIENT_CREATED = 'client.created';

    public const CLIENT_PHONE_REASSIGNED = 'client.phone_reassigned';

    public const CLIENT_UPDATED = 'client.updated';

    /** Выбор «Это тот же человек» в окне конфликта номера; не событие ленты. */
    public const CLIENT_SAME_PERSON_CONFIRMED = 'client.same_person_confirmed';

    public const PIN_TAKEN = 'pin.taken';

    public const PIN_AGREEMENT_SAVED = 'pin.agreement_saved';

    /** Правка записи в реестре: properties.changes — поле ⇒ [было, стало]. */
    public const PIN_REGISTER_EDITED = 'pin.register_edited';

    public const PIN_TRANSFERRED = 'pin.transferred';

    public const PIN_UNAVAILABLE = 'pin.unavailable';

    public const PIN_RELEASED = 'pin.released';

    public const PIN_WON = 'pin.won';

    public const OBJECT_CLOSED = 'object.closed';

    public const OBJECT_EXCLUSIVE_SET = 'object.exclusive_set';

    public const OBJECT_EXCLUSIVE_UNSET = 'object.exclusive_unset';

    public const CLIENT_EXCLUSIVE_SET = 'client.exclusive_set';

    public const CLIENT_EXCLUSIVE_UNSET = 'client.exclusive_unset';

    // Испытательный срок эксклюзива (решение 17.12.2026).
    public const CLIENT_PROBATION_STARTED = 'client.probation_started';

    public const CLIENT_PROBATION_CONFIRMED = 'client.probation_confirmed';

    public const CLIENT_PROBATION_REMOVED = 'client.probation_removed';

    public const OBJECT_PROBATION_STARTED = 'object.probation_started';

    public const OBJECT_PROBATION_CONFIRMED = 'object.probation_confirmed';

    public const OBJECT_PROBATION_REMOVED = 'object.probation_removed';

    public const DEAL_OPENED = 'deal.opened';

    public const DEAL_STAGE_CHANGED = 'deal.stage_changed';

    public const DEAL_WON = 'deal.won';

    public const DEAL_LOST = 'deal.lost';

    public const DEAL_INTAKE_CHANGED = 'deal.intake_changed';

    /** Срок договора аренды правили после закрытия сделки; не событие ленты. */
    public const DEAL_LEASE_CHANGED = 'deal.lease_changed';

    /** До конца аренды 30 дней: событие от системы, без автора. Идёт в общий чат. */
    public const LEASE_EXPIRING = 'lease.expiring';

    public const DEAL_PARTNER_SET = 'deal.partner_set';

    public const DEAL_PARTNER_REMOVED = 'deal.partner_removed';

    public const VIEWING_SCHEDULED = 'viewing.scheduled';

    public const VIEWING_RESCHEDULED = 'viewing.rescheduled';

    public const VIEWING_OUTCOME = 'viewing.outcome';

    public const TASK_CREATED = 'task.created';

    public const TASK_STATUS_CHANGED = 'task.status_changed';

    public const ARCHIVED = 'archived';

    public const RESTORED = 'restored';

    public const PORTAL_PUBLISH_REQUESTED = 'portal.publish_requested';

    public const PORTAL_PUBLISHED = 'portal.published';

    public const PORTAL_PUBLISH_FAILED = 'portal.publish_failed';

    public const PORTAL_UPDATED = 'portal.updated';

    public const PORTAL_REMOVED = 'portal.removed';

    public const PORTAL_DRAFT_SAVED = 'portal.draft_saved';

    public const PORTAL_PULLED = 'portal.pulled';

    public const PORTAL_PUSHED = 'portal.pushed';

    public const PORTAL_ACCEPTED = 'portal.accepted';

    public const PORTAL_EDITED = 'portal.edited';

    public const PORTAL_DRAFT_DELETED = 'portal.draft_deleted';

    public const PORTAL_SHEET_WRITTEN = 'portal.sheet_written';

    public const PORTAL_SHEET_FAILED = 'portal.sheet_failed';

    /** Не удалось действие с порталом, кроме публикации (у неё PORTAL_PUBLISH_FAILED); action — в свойствах. */
    public const PORTAL_ACTION_FAILED = 'portal.action_failed';

    public const PORTAL_ACCOUNT_SAVED = 'portal_account.saved';

    public const PORTAL_ACCOUNT_CLEARED = 'portal_account.cleared';

    /** Привязка Telegram; не события ленты. */
    public const TELEGRAM_LINKED = 'telegram.linked';

    public const TELEGRAM_UNLINKED = 'telegram.unlinked';

    public const COMPANY_CHAT_LINKED = 'company_chat.linked';

    public const COMPANY_CHAT_UNLINKED = 'company_chat.unlinked';

    public const LISTING_VIEWED = 'listing.viewed';

    /** Нажата «Собрать полную информацию»; не событие ленты. */
    public const LISTING_REFRESH_STARTED = 'listing.refresh_started';

    /** Агент вписал полный номер вместо маски; не событие ленты, самого номера в свойствах нет. */
    public const LISTING_PHONE_ADDED = 'listing.phone_added';

    /** Агент запросил полный номер myhome вне очереди; не событие ленты. */
    public const LISTING_PHONE_REQUESTED = 'listing.phone_requested';

    /** Поиск по сайтам; не событие ленты. */
    public const SEARCH_STARTED = 'search.started';

    public const SEARCH_FINISHED = 'search.finished';

    /** Сроки хранения: вопрос задан, ответ получен, промолчали. */
    public const RETENTION_ASKED = 'retention.asked';

    public const RETENTION_ANSWERED = 'retention.answered';

    public const RETENTION_EXPIRED = 'retention.expired';

    /** Настройка, не событие ленты. */
    public const DEAL_STAGES_SAVED = 'settings.deal_stages_saved';

    /** События ленты: всё про закрепления, сделки и показы. */
    public const FEED_EVENTS = [
        self::PIN_TAKEN,
        self::PIN_TRANSFERRED,
        self::PIN_UNAVAILABLE,
        self::PIN_RELEASED,
        self::PIN_WON,
        self::OBJECT_CLOSED,
        self::DEAL_OPENED,
        self::DEAL_STAGE_CHANGED,
        self::DEAL_WON,
        self::DEAL_LOST,
        self::VIEWING_SCHEDULED,
        self::VIEWING_RESCHEDULED,
        self::VIEWING_OUTCOME,
    ];

    /**
     * @param  array<string, mixed>  $properties
     * @param  ?CarbonInterface  $at  время события — для демо-данных в прошлом
     */
    public static function record(
        string $event,
        ?Model $subject,
        array $properties = [],
        ?User $causer = null,
        ?CarbonInterface $at = null,
    ): Activity {
        $causer ??= Auth::user();

        $logger = activity()->event($event)->withProperties($properties);
        if ($subject !== null) {
            $logger->performedOn($subject);
        }
        if ($causer !== null) {
            $logger->causedBy($causer);
        }

        /** @var Activity $activity */
        $activity = $logger->log($event);

        if ($at !== null) {
            $time = Carbon::instance($at);
            $activity->created_at = $time;
            $activity->updated_at = $time;
            $activity->save();
        }

        RetentionClock::onJournal($event, $subject, $properties, $causer, $at ?? now());
        self::feedCompanyChat($activity, $at);

        return $activity;
    }

    /**
     * Общий чат компании: после коммита, не для записей задним числом и не при заливке демо.
     * Сбой Telegram не должен ломать действие человека.
     */
    private static function feedCompanyChat(Activity $activity, ?CarbonInterface $at): void
    {
        if ($at !== null || Telegram::isMuted()) {
            return;
        }

        try {
            DB::afterCommit(function () use ($activity): void {
                try {
                    CompanyFeed::queue($activity);
                } catch (Throwable $e) {
                    report($e);
                }
            });
        } catch (Throwable $e) {
            report($e);
        }
    }
}
