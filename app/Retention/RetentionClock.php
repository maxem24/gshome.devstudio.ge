<?php

namespace App\Retention;

use App\Crm\Journal;
use App\Models\Client;
use App\Models\Deal;
use App\Models\ListingPin;
use App\Models\PortalPublication;
use App\Models\RetentionCheck;
use App\Models\User;
use App\Models\Viewing;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Дата последнего действия человека — от неё считаются сроки хранения (решение 21.12.2026).
 * Единственное место, где решается, какое событие журнала начинает срок заново. Чего нет в списках — не начинает:
 * открытие карточки, актуализация, действия системы.
 */
final class RetentionClock
{
    /** Событие про участие: субъект — само участие. */
    private const PIN = [
        Journal::PIN_TAKEN, Journal::PIN_AGREEMENT_SAVED, Journal::PIN_REGISTER_EDITED, Journal::PIN_TRANSFERRED,
    ];

    /** Субъект — объект, участие названо в `listing_pin_id`. */
    private const OBJECT = [Journal::OBJECT_EXCLUSIVE_SET, Journal::OBJECT_EXCLUSIVE_UNSET];

    /** Субъект — публикация. Итоги заданий портала сюда не входят: их пишет система от имени агента. */
    private const PUBLICATION = [Journal::PORTAL_PUBLISH_REQUESTED, Journal::PORTAL_EDITED, Journal::PORTAL_ACCEPTED];

    private const CLIENT = [
        Journal::CLIENT_CREATED, Journal::CLIENT_UPDATED, Journal::CLIENT_SAME_PERSON_CONFIRMED,
        Journal::CLIENT_PHONE_REASSIGNED, Journal::CLIENT_EXCLUSIVE_SET, Journal::CLIENT_EXCLUSIVE_UNSET,
        Journal::RESTORED,
    ];

    /** Действие по сделке и показу — это работа и с объектом, и с клиентом. */
    private const DEAL = [
        Journal::DEAL_OPENED, Journal::DEAL_STAGE_CHANGED, Journal::DEAL_INTAKE_CHANGED, Journal::DEAL_LEASE_CHANGED,
        Journal::DEAL_PARTNER_SET, Journal::DEAL_PARTNER_REMOVED, Journal::DEAL_LOST, Journal::DEAL_WON,
        Journal::VIEWING_SCHEDULED, Journal::VIEWING_RESCHEDULED, Journal::VIEWING_OUTCOME,
    ];

    /** @param  array<string, mixed>  $properties */
    public static function onJournal(string $event, ?Model $subject, array $properties, ?User $causer, CarbonInterface $at): void
    {
        if ($subject === null || $causer === null) {
            return;
        }

        if (in_array($event, self::DEAL, true)) {
            $deal = $subject instanceof Viewing ? $subject->deal : $subject;
            if ($deal instanceof Deal) {
                self::touchPin($deal->listing_pin_id, $at);
                self::touchClient($deal->client_id, $causer, $at);
            }

            return;
        }

        match (true) {
            $subject instanceof ListingPin && in_array($event, self::PIN, true) => self::touchPin($subject->id, $at),
            $subject instanceof PortalPublication && (in_array($event, self::PUBLICATION, true)
                || ($event === Journal::PORTAL_REMOVED && ($properties['manual'] ?? false) === true)) => self::touchPin($subject->listing_pin_id, $at),
            in_array($event, self::OBJECT, true) => self::touchPin((int) ($properties['listing_pin_id'] ?? 0), $at),
            $subject instanceof Client && in_array($event, self::CLIENT, true) => self::touchClient($subject->id, $causer, $at),
            default => null,
        };
    }

    public static function touch(ListingPin|Client $record, ?User $by, CarbonInterface $at): void
    {
        $record instanceof ListingPin ? self::touchPin($record->id, $at) : self::touchClient($record->id, $by, $at);
    }

    /** Запросом мимо модели: `updated_at` и несохранённые поля чужого экземпляра не задеваем. Назад дата не идёт. */
    private static function touchPin(int $id, CarbonInterface $at): void
    {
        ListingPin::withTrashed()->whereKey($id)->toBase()
            ->where(fn ($q) => $q->whereNull('retention_touched_at')->orWhere('retention_touched_at', '<', $at->toIso8601String()))
            ->update(['retention_touched_at' => $at->toIso8601String()]);
        RetentionChecks::onActivity(RetentionCheck::PIN, $id, $at);
    }

    private static function touchClient(int $id, ?User $by, CarbonInterface $at): void
    {
        Client::withTrashed()->whereKey($id)->toBase()
            ->where(fn ($q) => $q->whereNull('retention_touched_at')->orWhere('retention_touched_at', '<', $at->toIso8601String()))
            ->update(['retention_touched_at' => $at->toIso8601String()] + ($by === null ? [] : ['retention_touched_by' => $by->id]));
        RetentionChecks::onActivity(RetentionCheck::CLIENT, $id, $at);
    }
}
