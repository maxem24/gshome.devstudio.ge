<?php

namespace App\Crm;

use App\Crm\Exceptions\CrmForbidden;
use App\Enums\Direction;
use App\Models\Client;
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
