<?php

namespace App\Console\Commands;

use App\Enums\DealStatus;
use App\Enums\UserStatus;
use App\Models\Viewing;
use App\Notifications\ViewingOutcomeRequest;
use App\Notifications\ViewingReminder;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Throwable;

/** Уведомления CRM по расписанию: показ за 24 и за 2 часа, запрос итога через час после показа. */
class SendCrmNotifications extends Command
{
    protected $signature = 'crm:notifications';

    protected $description = 'Напоминания о показах и запросы итога';

    private const KIND_OUTCOME = 'outcome';

    public function handle(): int
    {
        $tz = config('crm.timezone');
        $now = CarbonImmutable::now($tz);

        $viewings = Viewing::query()
            ->whereNull('outcome')
            ->where('scheduled_at', '<=', $now->addHours(24))
            ->whereHas('deal', fn ($q) => $q
                ->where('status', DealStatus::Open)
                ->whereHas('agent', fn ($a) => $a->where('status', UserStatus::Active)))
            ->with('deal.agent.company', 'deal.pin')
            ->get();

        $sent = 0;
        foreach ($viewings as $viewing) {
            try {
                $sent += $this->process($viewing, $now);
            } catch (Throwable $e) {
                report($e);
            }
        }

        $this->info("Отправлено уведомлений: {$sent}");

        return self::SUCCESS;
    }

    private function process(Viewing $viewing, CarbonImmutable $now): int
    {
        $agent = $viewing->deal->agent;
        if ($agent === null || ! $agent->isWorking()) {
            return 0;
        }

        $at = CarbonImmutable::instance($viewing->scheduled_at)->setTimezone($now->getTimezone());
        $set = CarbonImmutable::instance($viewing->scheduled_set_at ?? $viewing->created_at);
        $sent = 0;

        foreach ($this->dueKinds($viewing, $now, $at, $set) as $kind => $sentOn) {
            // Сначала запись, потом отправка: параллельный запуск вставит 0 строк и промолчит.
            $claimed = DB::table('viewing_reminders')->insertOrIgnore([
                'viewing_id' => $viewing->id,
                'kind' => $kind,
                'sent_on' => $sentOn,
            ]);
            if ($claimed !== 1) {
                continue;
            }
            $notification = $kind === self::KIND_OUTCOME
                ? new ViewingOutcomeRequest($viewing)
                : new ViewingReminder($viewing, $kind);
            $this->deliver($agent, $notification);
            $sent++;
        }

        return $sent;
    }

    private function deliver(object $agent, BaseNotification $notification): void
    {
        Notification::send($agent, $notification);
    }

    /**
     * Какие уведомления пора слать и под какой датой их помечать.
     * «За 24/2 часа» — по дню показа (одно на показ), запрос итога — по сегодняшнему дню.
     *
     * @return array<string, string>
     */
    private function dueKinds(Viewing $viewing, CarbonImmutable $now, CarbonImmutable $at, CarbonImmutable $set): array
    {
        $due = [];
        $h24 = $at->subHours(24);
        $h2 = $at->subHours(2);

        // Показ назначили (перенесли) позже, чем за 24 часа, — «за 24 часа» ему не нужно.
        if ($now >= $h24 && $now < $h2 && $set <= $h24) {
            $due[ViewingReminder::BEFORE_24H] = $at->toDateString();
        }
        if ($now >= $h2 && $now < $at && $set <= $h2) {
            $due[ViewingReminder::BEFORE_2H] = $at->toDateString();
        }
        if ($this->outcomeDue($viewing, $now, $at)) {
            $due[self::KIND_OUTCOME] = $now->toDateString();
        }

        return $due;
    }

    private function outcomeDue(Viewing $viewing, CarbonImmutable $now, CarbonImmutable $at): bool
    {
        $length = (int) config('telegram.viewing_length_minutes');
        if ($now < $at->addMinutes($length) || $this->isQuietHour($now)) {
            return false;
        }

        $last = DB::table('viewing_reminders')
            ->where('viewing_id', $viewing->id)
            ->where('kind', self::KIND_OUTCOME)
            ->max('sent_on');

        if ($last === null) {
            return true;
        }

        return $last < $now->toDateString() && $now >= $now->setTime(10, 0);
    }

    /** Тихие часы из config('telegram.quiet_hours'): интервал может переходить через полночь. */
    private function isQuietHour(CarbonImmutable $now): bool
    {
        $quiet = config('telegram.quiet_hours');
        $minutes = $now->hour * 60 + $now->minute;
        $from = $this->minutes($quiet['from']);
        $to = $this->minutes($quiet['to']);

        return $from > $to ? ($minutes >= $from || $minutes < $to) : ($minutes >= $from && $minutes < $to);
    }

    private function minutes(string $hhmm): int
    {
        [$h, $m] = array_map('intval', explode(':', $hhmm));

        return $h * 60 + $m;
    }
}
