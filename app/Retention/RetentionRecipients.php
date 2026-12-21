<?php

namespace App\Retention;

use App\Enums\DealStatus;
use App\Models\Client;
use App\Models\Deal;
use App\Models\ListingPin;
use App\Models\User;
use Illuminate\Support\Collection;

/** Кто отвечает за запись. */
final class RetentionRecipients
{
    /**
     * Участие — держатель. Клиент — агенты и партнёры открытых сделок, иначе последний, кто с ним работал, иначе создатель.
     *
     * @return Collection<int, User>
     */
    public static function responsible(ListingPin|Client $record): Collection
    {
        if ($record instanceof ListingPin) {
            return collect([$record->holder]);
        }
        $deals = Deal::query()->where('client_id', $record->id)->where('status', DealStatus::Open)->with('agent', 'partner')->get();
        $people = $deals->flatMap(fn (Deal $d): array => [$d->agent, $d->partner])->filter()->unique('id')->values();
        if ($people->isNotEmpty()) {
            return $people;
        }
        $last = User::query()->find($record->retention_touched_by ?? $record->created_by) ?? User::query()->find($record->created_by);

        return collect([$last])->filter()->values();
    }
}
