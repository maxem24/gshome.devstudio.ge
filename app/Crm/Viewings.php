<?php

namespace App\Crm;

use App\Enums\ViewingOutcome;
use App\Models\Deal;
use App\Models\User;
use App\Models\Viewing;
use App\Notifications\ViewingReminder;
use App\Notifications\ViewingScheduled;
use App\Telegram\Telegram;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Показы по сделке. Права — те же, что у сделки (Deals::canManage). */
class Viewings
{
    public function __construct(private readonly Deals $deals, private readonly Pins $pins) {}

    public function schedule(Deal $deal, CarbonInterface $at, ?string $notes, User $by): Viewing
    {
        $viewing = DB::transaction(function () use ($deal, $at, $notes, $by): Viewing {
            $this->deals->lockOpen($deal, $by);
            $viewing = $deal->viewings()->create(['scheduled_at' => $at, 'scheduled_set_at' => now(), 'notes' => $notes]);
            Journal::record(Journal::VIEWING_SCHEDULED, $viewing, $this->props($viewing) + ['new_at' => $at->toIso8601String()], $by);
            $this->pins->touch($deal->pin);

            return $viewing;
        });
        $this->notifyScheduled($viewing, null, $by);

        return $viewing;
    }

    public function reschedule(Viewing $viewing, CarbonInterface $at, User $by): void
    {
        $deal = $viewing->deal;
        $old = $viewing->scheduled_at;
        DB::transaction(function () use ($viewing, $deal, $at, $by, $old): void {
            $this->deals->lockOpen($deal, $by);
            // Новое время — новые напоминания: служебные отметки старого времени мешали бы им (ключ — дата показа).
            DB::table('viewing_reminders')->where('viewing_id', $viewing->id)
                ->whereIn('kind', [ViewingReminder::BEFORE_24H, ViewingReminder::BEFORE_2H])->delete();
            $viewing->update(['scheduled_at' => $at, 'scheduled_set_at' => now()]);
            Journal::record(Journal::VIEWING_RESCHEDULED, $viewing, $this->props($viewing) + [
                'old_at' => $old->toIso8601String(),
                'new_at' => $at->toIso8601String(),
            ], $by);
            $this->pins->touch($deal->pin);
        });
        $this->notifyScheduled($viewing, $old, $by);
    }

    public function recordOutcome(Viewing $viewing, ViewingOutcome $outcome, User $by): void
    {
        $deal = $viewing->deal;
        DB::transaction(function () use ($viewing, $deal, $outcome, $by): void {
            $this->deals->lockOpen($deal, $by);
            $viewing->update(['outcome' => $outcome, 'outcome_at' => now()]);
            Journal::record(Journal::VIEWING_OUTCOME, $viewing, $this->props($viewing) + [
                'outcome' => $outcome->value,
                'at' => $viewing->outcome_at->toIso8601String(),
            ], $by);
            $this->pins->touch($deal->pin);
        });
    }

    /**
     * Агенту сделки и партнёру, кроме того, кто назначил. Только после коммита, и сбой уведомлений
     * не ломает действие. Заливка демо (Telegram::muted) никого не уведомляет: ни Telegram, ни колокольчик.
     */
    private function notifyScheduled(Viewing $viewing, ?CarbonInterface $from, User $by): void
    {
        if (Telegram::isMuted()) {
            return;
        }

        DB::afterCommit(function () use ($viewing, $from, $by): void {
            try {
                $deal = $viewing->deal;
                $recipients = collect([$deal->agent, $deal->partner])
                    ->filter(fn (?User $user): bool => $user !== null && $user->isNot($by) && $user->isWorking())
                    ->unique('id');
            } catch (Throwable $e) {
                report($e);

                return;
            }
            // Сбой на одном получателе не отменяет остальных.
            foreach ($recipients as $user) {
                try {
                    $user->notify(new ViewingScheduled($viewing, $from));
                } catch (Throwable $e) {
                    report($e);
                }
            }
        });
    }

    /** @return array<string, int> */
    private function props(Viewing $viewing): array
    {
        return ['viewing_id' => $viewing->id, 'deal_id' => $viewing->deal_id, 'listing_id' => $viewing->deal->pin->listing_id];
    }
}
