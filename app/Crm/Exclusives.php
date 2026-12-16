<?php

namespace App\Crm;

use App\Crm\Exceptions\CrmForbidden;
use App\Enums\Direction;
use App\Models\Client;
use App\Models\Deal;
use App\Models\ListingObject;
use App\Models\ListingPin;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Эксклюзив аренды (спека 2026-12-09-exclusive-rent). Отметка, а не замок: объект по-прежнему ведут
 * несколько агентов (решение 26.11), отметка одна на объект и одна на клиента. Ставит и снимает её
 * тот, кто и так может вести участие / править клиента; повторное нажатие снимает.
 */
final class Exclusives
{
    public function __construct(private readonly Pins $pins) {}

    /**
     * @return bool стоит ли отметка после нажатия
     *
     * @throws CrmForbidden
     */
    public function toggleObject(ListingPin $pin, User $by): bool
    {
        if (! $pin->isActive() || $pin->direction !== Direction::Rent || ! $this->pins->canManage($pin, $by)) {
            throw new CrmForbidden('Exclusive is only for an active rent participation the user manages.');
        }

        return DB::transaction(function () use ($pin, $by): bool {
            $object = ListingObject::query()->whereKey($pin->object_id)->lockForUpdate()->first();
            if ($object === null || ! $object->isOpen()) {
                throw new CrmForbidden('Object is closed.');
            }
            $on = $object->exclusive_at === null;
            $object->update($on ? ['exclusive_at' => now(), 'exclusive_by' => $by->id] : ['exclusive_at' => null, 'exclusive_by' => null]);
            Journal::record($on ? Journal::OBJECT_EXCLUSIVE_SET : Journal::OBJECT_EXCLUSIVE_UNSET, $object, [
                'listing_id' => $object->listing_id, 'listing_pin_id' => $pin->id,
            ], $by);

            return $on;
        });
    }

    /**
     * @return bool стоит ли отметка после нажатия
     *
     * @throws CrmForbidden
     */
    /**
     * Сданная аренда: арендатор и объект сдающего — на испытательном сроке до конца первого договора
     * (решение 17.12.2026). Кто уже в эксклюзиве или на пробе, тот так и остаётся. Вызывается в транзакции win.
     */
    public function startProbation(Deal $deal, User $by): void
    {
        if ($deal->lease_ends_on === null || $deal->pin->direction !== Direction::Rent) {
            return;
        }
        $fields = ['probation_until' => $deal->lease_ends_on, 'probation_deal_id' => $deal->id];

        $client = Client::query()->whereKey($deal->client_id)->lockForUpdate()->first();
        if ($client !== null && $client->exclusive_at === null && $client->probation_until === null) {
            $client->forceFill($fields)->save();
            Journal::record(Journal::CLIENT_PROBATION_STARTED, $client, ['deal_id' => $deal->id, 'until' => $deal->lease_ends_on->toDateString()], $by);
        }

        $object = ListingObject::query()->whereKey($deal->pin->object_id)->lockForUpdate()->first();
        if ($object !== null && $object->exclusive_at === null && $object->probation_until === null) {
            $object->forceFill($fields)->save();
            Journal::record(Journal::OBJECT_PROBATION_STARTED, $object, ['deal_id' => $deal->id, 'listing_id' => $object->listing_id, 'until' => $deal->lease_ends_on->toDateString()], $by);
        }
    }

    /** Новая дата конца договора — новый конец пробы у тех, кто на пробе по этой сделке. */
    public function moveProbation(Deal $deal): void
    {
        foreach ([Client::class, ListingObject::class] as $model) {
            $model::query()->where('probation_deal_id', $deal->id)->whereNotNull('probation_until')
                ->update(['probation_until' => $deal->lease_ends_on]);
        }
    }

    /**
     * Решение после разговора: подтвердить в эксклюзив или убрать из списка. По каждому отдельно;
     * решает агент сделки или его руководитель (право manage на сделку).
     *
     * @param  'client'|'object'  $side
     *
     * @throws CrmForbidden
     */
    public function decideProbation(Deal $deal, string $side, bool $confirm, User $by): void
    {
        if (! $by->can('manage', $deal)) {
            throw new CrmForbidden('Only the deal agent or their lead decides the probation.');
        }
        DB::transaction(function () use ($deal, $side, $confirm, $by): void {
            $record = ($side === 'client' ? Client::query() : ListingObject::query())
                ->where('probation_deal_id', $deal->id)->whereNotNull('probation_until')->lockForUpdate()->first();
            if ($record === null) {
                throw new CrmForbidden('Nothing on probation for this deal.');
            }
            $record->forceFill(['probation_until' => null, 'probation_deal_id' => null]
                + ($confirm ? ['exclusive_at' => now(), 'exclusive_by' => $by->id] : []))->save();
            $event = match (true) {
                $side === 'client' && $confirm => Journal::CLIENT_PROBATION_CONFIRMED,
                $side === 'client' => Journal::CLIENT_PROBATION_REMOVED,
                $confirm => Journal::OBJECT_PROBATION_CONFIRMED,
                default => Journal::OBJECT_PROBATION_REMOVED,
            };
            Journal::record($event, $record, ['deal_id' => $deal->id], $by);
        });
    }

    public function toggleClient(Client $client, User $by): bool
    {
        if (! $client->isRentSide() || ! $by->can('update', $client)) {
            throw new CrmForbidden('Exclusive is only for a rent client the user may edit.');
        }

        return DB::transaction(function () use ($client, $by): bool {
            $locked = Client::query()->whereKey($client->id)->lockForUpdate()->firstOrFail();
            $on = $locked->exclusive_at === null;
            $locked->forceFill($on ? ['exclusive_at' => now(), 'exclusive_by' => $by->id] : ['exclusive_at' => null, 'exclusive_by' => null])->save();
            Journal::record($on ? Journal::CLIENT_EXCLUSIVE_SET : Journal::CLIENT_EXCLUSIVE_UNSET, $locked, [], $by);
            $client->setRawAttributes($locked->getAttributes(), true);

            return $on;
        });
    }
}
