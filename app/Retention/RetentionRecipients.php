<?php

namespace App\Retention;

use App\Access\OrgAccess;
use App\Enums\DealStatus;
use App\Models\Client;
use App\Models\Deal;
use App\Models\ListingPin;
use App\Models\RetentionCheck;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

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

    /**
     * Вопросы, на которые человек вправе ответить: то же, что RetentionChecks::canAnswer, одним запросом —
     * меню считает их на каждой странице.
     *
     * @param  Builder<RetentionCheck>  $query
     * @return Builder<RetentionCheck>
     */
    public static function askedOf(Builder $query, User $viewer): Builder
    {
        $people = fn (): Builder => OrgAccess::visibleUsers($viewer)->select('users.id');
        $deals = fn (QueryBuilder $q): QueryBuilder => $q->selectRaw('1')->from('deals')
            ->whereColumn('deals.client_id', 'clients.id')->where('deals.status', DealStatus::Open->value)->whereNull('deals.deleted_at');

        return $query->open()->where(fn (Builder $w) => $w
            ->where(fn (Builder $q) => $q->where('subject_type', RetentionCheck::PIN)->whereIn('subject_id', ListingPin::query()
                ->where('status', ListingPin::ACTIVE)->whereIn('user_id', $people())->select('id')))
            ->orWhere(fn (Builder $q) => $q->where('subject_type', RetentionCheck::CLIENT)->whereIn('subject_id', Client::query()
                ->where(fn (Builder $c) => $c
                    ->whereExists(fn (QueryBuilder $d) => $deals($d)->where(fn (QueryBuilder $a) => $a
                        ->whereIn('deals.user_id', $people())->orWhereIn('deals.partner_user_id', $people())))
                    ->orWhere(fn (Builder $n) => $n->whereNotExists(fn (QueryBuilder $d) => $deals($d))
                        ->whereIn(DB::raw('coalesce(clients.retention_touched_by, clients.created_by)'), $people())))
                ->select('clients.id'))));
    }
}
