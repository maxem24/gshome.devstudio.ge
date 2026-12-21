<?php

namespace App\Retention;

use App\Enums\ClientTag;
use App\Enums\DealStatus;
use App\Models\Client;
use App\Models\Deal;
use App\Models\ListingPin;
use App\Models\Viewing;
use App\Portals\PublicationStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/** Когда выходит срок и что защищает запись от удаления (спека 2026-12-21-data-retention-design). */
final class RetentionPolicy
{
    /** null — срока нет: клиент только собственник, его срок идёт по объекту. */
    public function dueAt(ListingPin|Client $record, ?CarbonImmutable $notBefore): ?CarbonImmutable
    {
        $dates = $record instanceof ListingPin
            ? [$record->retention_touched_at ?? $record->last_activity_at ?? $record->created_at, $record->object?->site_updated_at, $notBefore]
            : [$record->retention_touched_at ?? $record->updated_at, $notBefore];
        $start = null;
        foreach ($dates as $date) {
            if ($date !== null && ($start === null || $date->greaterThan($start))) {
                $start = $date;
            }
        }
        if ($start === null) {
            return null;
        }
        // Месяц прибавляем по Тбилиси: в UTC у границы суток получился бы другой день.
        $start = CarbonImmutable::instance($start)->setTimezone(config('crm.timezone'));

        if ($record instanceof ListingPin) {
            return $start->addMonthNoOverflow();
        }
        $tags = $record->tags ?? [];

        return match (true) {
            in_array(ClientTag::Buyer->value, $tags, true) => $start->addMonthNoOverflow(),
            $tags === [], in_array(ClientTag::Tenant->value, $tags, true) => $start->addDays((int) config('retention.tenant_days')),
            default => null,
        };
    }

    /** Без метки не понять ни срок, ни роль: просим агента её поставить, запись не удаляем. */
    public function needsTag(Client $client): bool
    {
        return ($client->tags ?? []) === [];
    }

    /**
     * @return list<string> что не даёт удалить: deal, agreement, exclusive, viewing, publication, role
     *
     * @phpstan-impure
     */
    public function protections(ListingPin|Client $record): array
    {
        $pin = $record instanceof ListingPin ? $record : null;
        $owner = $pin === null ? $record : $pin->object;
        $column = $pin === null ? 'client_id' : 'listing_pin_id';
        $found = [
            'deal' => Deal::query()->where($column, $record->getKey())->whereIn('status', [DealStatus::Open, DealStatus::Won])->exists(),
            'agreement' => $pin?->agreed_at !== null,
            'exclusive' => $owner !== null && ($owner->getAttribute('exclusive_at') !== null
                || ($owner->probation_until !== null && $owner->probation_until->toDateString() >= now(config('crm.timezone'))->toDateString())),
            'viewing' => Viewing::query()->whereNull('outcome')->where('scheduled_at', '>', now()->toIso8601String())
                ->whereHas('deal', fn (Builder $q) => $q->where($column, $record->getKey())->where('status', DealStatus::Open))->exists(),
            // Он же собственник: пока есть вторая роль, человека не стираем.
            'role' => $record instanceof Client
                && array_intersect([ClientTag::Seller->value, ClientTag::Landlord->value], $record->tags ?? []) !== [],
            'publication' => $pin !== null && $pin->publications()->whereIn('status', [
                PublicationStatus::Queued, PublicationStatus::Publishing, PublicationStatus::Published, PublicationStatus::Unknown,
            ])->exists(),
        ];

        return array_keys(array_filter($found));
    }
}
