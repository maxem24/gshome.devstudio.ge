<?php

namespace App\Telegram;

use App\Jobs\DeliverTelegramMessage;
use App\Models\Company;
use App\Models\Deal;
use App\Models\TelegramMessage;
use App\Models\Viewing;
use Illuminate\Support\Collection;
use Spatie\Activitylog\Models\Activity;

/** Общий чат компании: событие журнала → строка учёта и джоба отправки. Текст собирается при отправке (CompanyMessage). */
final class CompanyFeed
{
    public static function queue(Activity $activity): void
    {
        /** @var list<string> $events */
        $events = config('telegram.company_events', []);
        if (! in_array($activity->event, $events, true)) {
            return;
        }

        $deal = self::dealOf($activity);
        if ($deal === null) {
            return;
        }

        foreach (self::recipients($deal) as $company) {
            if (! $company->canReceiveTelegram()) {
                continue;
            }

            $now = now();
            $inserted = TelegramMessage::query()->insertOrIgnore([
                'kind' => TelegramMessage::KIND_COMPANY,
                'company_id' => $company->id,
                'chat_id' => $company->telegram_chat_id,
                'activity_id' => $activity->id,
                'status' => TelegramMessage::PENDING,
                'api_failures' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            // Повторная постановка того же события (activity, chat) — не новая отправка.
            $row = $inserted === 1
                ? TelegramMessage::query()->where('activity_id', $activity->id)->where('chat_id', $company->telegram_chat_id)->first()
                : null;
            if ($row !== null) {
                DeliverTelegramMessage::dispatch($row->id)->afterCommit();
            }
        }
    }

    /** @return Collection<int, Company> компания агента сделки и, если другая, компания партнёра */
    public static function recipients(Deal $deal): Collection
    {
        return collect([$deal->agent?->company, $deal->partner?->company])
            ->filter()
            ->unique('id')
            ->values();
    }

    public static function dealOf(Activity $activity): ?Deal
    {
        $subject = $activity->subject;

        return match (true) {
            $subject instanceof Deal => $subject,
            $subject instanceof Viewing => $subject->deal,
            default => null,
        };
    }
}
