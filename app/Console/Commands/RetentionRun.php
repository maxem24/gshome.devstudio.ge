<?php

namespace App\Console\Commands;

use App\Crm\TeamRecipients;
use App\Jobs\CheckRetentionSite;
use App\Models\ListingObject;
use App\Models\ListingPin;
use App\Models\RetentionCheck;
use App\Notifications\RetentionQuestion;
use App\RealEstate\Listing;
use App\RealEstate\RealEstateClient;
use App\Retention\RetentionChecks;
use App\Retention\RetentionMode;
use App\Retention\RetentionRecipients;
use App\Retention\RetentionScan;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Сроки хранения, раз в 10 минут. Ничего не удаляет. off — выходит сразу; report — только даты обновления с сайтов;
 * ask — проверки на сайтах, вопросы, напоминания и «не ответили».
 */
class RetentionRun extends Command
{
    protected $signature = 'retention:run';

    protected $description = 'Сроки хранения: проверить на сайтах, спросить агентов, напомнить';

    public function handle(RetentionChecks $checks, RetentionScan $scan, RealEstateClient $client): int
    {
        $mode = RetentionMode::current();
        if ($mode === RetentionMode::OFF) {
            return self::SUCCESS;
        }
        $now = CarbonImmutable::now(config('crm.timezone'));
        $this->step(fn () => $this->siteDates($client, $now));
        if ($mode !== RetentionMode::ASK) {
            return self::SUCCESS;
        }

        $this->step(fn () => $checks->closeObsolete());
        $this->step(fn () => $checks->expireDue());
        $this->step(fn () => $this->siteChecks($scan, $now));
        $this->step(fn () => $this->openQuestions($checks, $scan, $now));
        foreach (RetentionCheck::query()->where('status', RetentionCheck::WAITING)->orderBy('id')->get() as $check) {
            $this->step(fn () => $this->notify($check, $now));
        }

        return self::SUCCESS;
    }

    /** Сбой одного шага не останавливает остальные. */
    private function step(callable $step): void
    {
        try {
            $step();
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Раз в сутки — когда объявления обновлялись на сайтах; карточки из базы Real Estate, сборщиков не трогаем. */
    private function siteDates(RealEstateClient $client, CarbonImmutable $now): void
    {
        if (! Cache::add('retention:site-dates:'.$now->toDateString(), true, 86400)) {
            return;
        }
        ListingObject::query()->where('status', ListingObject::OPEN)->whereHas('activePins')->orderBy('id')
            ->chunkById(50, function ($objects) use ($client): void {
                $cards = $client->listingsByIds($objects->pluck('listing_id')->map(fn ($id): int => (int) $id)->all());
                foreach ($objects as $object) {
                    $card = $cards[$object->listing_id] ?? null;
                    $at = $card instanceof Listing ? $card->sortAt : null;
                    if ($at !== null && ($object->site_updated_at === null || $at->greaterThan($object->site_updated_at))) {
                        $object->forceFill(['site_updated_at' => $at])->save();
                    }
                }
            });
    }

    /** Заранее, за сутки до срока и понемногу: у проверок общий лимит с кнопкой «Актуализировать». */
    private function siteChecks(RetentionScan $scan, CarbonImmutable $now): void
    {
        $fresh = $now->subHours((int) config('retention.site_fresh_hours'));
        $retry = $now->subHours((int) config('retention.site_retry_hours'));
        $asked = RetentionCheck::query()->open()->where('subject_type', RetentionCheck::PIN)->pluck('subject_id')->all();

        $scan->pins($now->addDay(), RetentionMode::askedSince())
            ->reject(fn (ListingPin $pin): bool => in_array($pin->id, $asked, true))
            ->map(fn (ListingPin $pin): ?ListingObject => $pin->object)->filter()->unique('id')
            ->filter(fn (ListingObject $o): bool => ($o->site_checked_at === null || $o->site_checked_at->lessThan($fresh))
                && ($o->site_attempted_at === null || $o->site_attempted_at->lessThan($retry)))
            ->take((int) config('retention.site_checks_per_run'))
            ->each(function (ListingObject $object) use ($now): void {
                $object->forceFill(['site_attempted_at' => $now])->save(); // очередь может стоять: второй раз не ставим
                CheckRetentionSite::dispatch($object->id);
            });
    }

    private function openQuestions(RetentionChecks $checks, RetentionScan $scan, CarbonImmutable $now): void
    {
        if ($now->hour < (int) config('retention.ask_from_hour') || $now->hour >= (int) config('retention.ask_until_hour')) {
            return;
        }
        foreach ($scan->pins($now, RetentionMode::askedSince())->concat($scan->clients($now, RetentionMode::askedSince())) as $record) {
            $this->step(fn () => $checks->open($record));
        }
    }

    /**
     * В день вопроса — сам вопрос, в следующие дни — напоминание в 12:00, кроме дня, когда попросили отложить.
     * Сначала запись, потом отправка: параллельный запуск вставит 0 строк и промолчит.
     */
    private function notify(RetentionCheck $check, CarbonImmutable $now): void
    {
        $today = $now->toDateString();
        $first = $check->asked_at->copy()->setTimezone($now->getTimezone())->toDateString() === $today;
        if (! $first && ($now->hour < (int) config('retention.remind_hour') || $now->hour >= (int) config('retention.ask_until_hour')
            || $check->snoozed_on?->toDateString() === $today)) {
            return;
        }
        $record = $check->record();
        if ($record === null) {
            return;
        }
        $kind = $first ? RetentionQuestion::ASK : RetentionQuestion::REMIND;
        foreach (TeamRecipients::for(RetentionRecipients::responsible($record)) as $user) {
            $claimed = DB::table('retention_notices')->insertOrIgnore([
                'retention_check_id' => $check->id, 'user_id' => $user->id, 'kind' => $kind, 'sent_on' => $today,
            ]);
            if ($claimed === 1) {
                $this->step(fn () => Notification::send($user, new RetentionQuestion($check, $kind)));
            }
        }
    }
}
