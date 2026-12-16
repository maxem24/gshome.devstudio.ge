<?php

namespace App\Crm;

use App\Enums\DealStatus;
use App\Enums\Direction;
use App\Models\Deal;
use App\Models\Task;
use App\Models\User;
use App\Models\Viewing;
use Illuminate\Support\Collection;

/** «Мои задачи»: открытые задачи и показы без итога, по времени; без срока — в конце. */
class Agenda
{
    /** @return Collection<int, AgendaItem> */
    public function for(User $user): Collection
    {
        $tasks = Task::query()
            ->where('assignee_id', $user->id)
            ->where('status', 'open')
            ->get()
            ->map(fn (Task $t) => new AgendaItem('task', $t->id, $t->body, $t->due_at, $t->due_at?->isPast() ?? false));

        $viewings = Viewing::query()
            ->whereNull('outcome')
            ->whereHas('deal', fn ($q) => $q
                ->where('status', DealStatus::Open->value)
                ->where('user_id', $user->id))
            ->get()
            ->map(fn (Viewing $v) => new AgendaItem(
                'viewing',
                $v->id,
                trim(__('gshome.crm.tasks.viewing', [], $user->locale->value).' '.$v->notes),
                $v->scheduled_at,
                $v->scheduled_at->isPast(),
            ));

        // Старые выигранные аренды без дат договора: напоминание, пока срок не внесут (id — сделка).
        $leases = Deal::query()
            ->where('user_id', $user->id)
            ->where('status', DealStatus::Won->value)
            ->whereNull('lease_starts_on')
            ->whereHas('pin', fn ($q) => $q->where('direction', Direction::Rent->value))
            ->get()
            ->map(fn (Deal $d) => new AgendaItem(
                'lease',
                $d->id,
                __('gshome.crm.agenda.lease', ['id' => $d->id], $user->locale->value),
                null,
                false,
            ));

        // Испытательный срок кончился, решения по эксклюзиву нет — напоминание агенту сделки (id — сделка).
        $today = now((string) config('crm.timezone'))->toDateString();
        $ended = fn ($q) => $q->whereColumn('probation_deal_id', 'deals.id')->whereDate('probation_until', '<=', $today);
        $probations = Deal::query()
            ->where('user_id', $user->id)
            ->where('status', DealStatus::Won->value)
            ->where(fn ($q) => $q->whereExists(fn ($e) => $ended($e->selectRaw('1')->from('clients')))
                ->orWhereExists(fn ($e) => $ended($e->selectRaw('1')->from('listing_objects'))))
            ->get()
            ->map(fn (Deal $d) => new AgendaItem(
                'probation',
                $d->id,
                __('gshome.crm.agenda.probation', ['id' => $d->id], $user->locale->value),
                null,
                true,
            ));

        return $tasks->concat($viewings)->concat($leases)->concat($probations)
            ->sortBy(fn (AgendaItem $i) => $i->at?->getTimestamp() ?? PHP_INT_MAX)
            ->values();
    }
}
