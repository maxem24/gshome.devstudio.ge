<?php

namespace App\Telegram\Messages;

use App\Crm\DealStages;
use App\Enums\DealStatus;
use App\Filament\Resources\Deals\DealResource;
use App\Models\Company;
use App\Models\Deal;
use App\Models\TelegramMessage;
use App\Models\User;
use App\Models\Viewing;
use App\Telegram\CompanyFeed;
use App\Telegram\OutgoingMessage;
use Carbon\Carbon;
use Spatie\Activitylog\Models\Activity;

/**
 * Сообщение в общий чат компании по событию журнала. Свободный текст (причина отказа, заметки) не выводится;
 * имена и названия экранируются.
 */
final class CompanyMessage
{
    /** `null` — субъект исчез или событие больше не актуально (Delivery пометит строку «пропущена»). */
    public static function render(TelegramMessage $row): ?OutgoingMessage
    {
        $company = $row->company;
        $activity = $row->activity_id !== null ? Activity::query()->find($row->activity_id) : null;
        if ($company === null || $activity === null) {
            return null;
        }

        $deal = CompanyFeed::dealOf($activity);
        if ($deal === null) {
            return null;
        }
        $deal->loadMissing('agent.teamLead', 'partner', 'pin.object', 'client');

        // Партнёра могли снять, пока сообщение ждало: чужой компании телефоны клиента больше не показываем.
        if (! CompanyFeed::recipients($deal)->contains('id', $company->id)) {
            return null;
        }

        $locale = $company->telegram_locale;
        $subject = $activity->subject;
        $body = match ($activity->event) {
            'viewing.scheduled', 'viewing.rescheduled' => $subject instanceof Viewing ? self::viewing($subject, $company, $activity, $row) : null,
            'viewing.outcome' => $subject instanceof Viewing ? self::outcome($subject, $deal, $activity, $locale) : null,
            'deal.opened' => __('telegram.company.opened', ['agent' => self::agent($deal, $locale), 'listing' => self::listing($deal)], $locale),
            'deal.stage_changed' => __('telegram.company.stage_changed', [
                'agent' => self::agent($deal, $locale),
                'listing' => self::listing($deal),
                'stage' => e(self::stage($activity->getExtraProperty('to'), $locale)),
            ], $locale),
            'deal.won' => __('telegram.company.won', ['listing' => self::listing($deal), 'sum' => self::sum($activity)], $locale),
            'deal.lost' => __('telegram.company.lost', ['agent' => self::agent($deal, $locale), 'listing' => self::listing($deal)], $locale),
            'lease.expiring' => self::lease($deal, $company, $activity, $row),
            default => null,
        };
        if ($body === null) {
            return null;
        }

        $link = '<a href="'.e(DealResource::getUrl('view', ['record' => $deal])).'">'.e(__('telegram.personal.open_deal', [], $locale)).'</a>';

        return new OutgoingMessage($body."\n".$link);
    }

    private static function viewing(Viewing $viewing, Company $company, Activity $activity, TelegramMessage $row): ?string
    {
        $locale = $company->telegram_locale;
        $deal = $viewing->deal;
        $from = $activity->event === 'viewing.rescheduled' && is_string($old = $activity->getExtraProperty('old_at')) ? Carbon::parse($old) : null;

        $card = ViewingCard::render($viewing, $company, $from, $row);
        if ($card === null) {
            return null;
        }

        $head = '📅 '.self::agent($deal, $locale).' · '.__($from === null ? 'telegram.company.viewing' : 'telegram.company.viewing_moved', [
            'from' => $from !== null ? ViewingCard::time($from) : '',
        ], $locale);

        return $head."\n".$card;
    }

    private static function lease(Deal $deal, Company $company, Activity $activity, TelegramMessage $row): ?string
    {
        $locale = $company->telegram_locale;
        $end = $deal->lease_ends_on;
        // Договор уже продлили или сделку исправили — сообщение устарело.
        if ($end === null || $deal->status !== DealStatus::Won) {
            return null;
        }
        // Срок поменяли после записи в журнал: сообщение про старую дату.
        if ($activity->getExtraProperty('lease_ends_on') !== $end->toDateString()) {
            return null;
        }
        $at = $activity->created_at ?? now();
        $days = max(0, (int) $at->copy()->timezone(config()->string('crm.timezone'))->startOfDay()->diffInDays($end->copy()->startOfDay(), false));

        $head = '🏠 '.self::agent($deal, $locale).' · '.__('telegram.company.lease_expiring', [
            'days' => $days,
            'date' => $end->format('d.m'),
            'listing' => self::listing($deal),
        ], $locale);
        $lines = ViewingCard::contactLines(ViewingCard::listingFor($deal->pin->listing_id, $company, $row), $deal);

        return implode("\n", [$head, ...$lines]);
    }

    private static function outcome(Viewing $viewing, Deal $deal, Activity $activity, string $locale): string
    {
        $key = $activity->getExtraProperty('outcome') ?? $viewing->outcome?->value;

        return __('telegram.company.outcome', [
            'agent' => self::agent($deal, $locale),
            'listing' => self::listing($deal),
            'outcome' => e(is_string($key) ? __('gshome.crm.viewing_outcome.'.$key, [], $locale) : ''),
        ], $locale);
    }

    /** «Имя Фамилия (команда Гиорги)»; руководитель команды — без скобок. */
    private static function agent(Deal $deal, string $locale): string
    {
        $agent = $deal->agent;
        if (! $agent instanceof User) {
            return '';
        }
        $name = e($agent->name);
        $lead = $agent->teamLead;
        if ($lead === null || $lead->is($agent)) {
            return $name;
        }

        return $name.' ('.e(__('telegram.company.team', ['lead' => explode(' ', $lead->name)[0]], $locale)).')';
    }

    private static function listing(Deal $deal): string
    {
        $title = $deal->pin->object?->title;

        return ($title !== null && $title !== '' ? e($title).' ' : '').'#'.$deal->pin->listing_id;
    }

    private static function stage(mixed $key, string $locale): string
    {
        return is_string($key) ? (DealStages::find($key)?->label($locale) ?? $key) : '';
    }

    private static function sum(Activity $activity): string
    {
        $amount = $activity->getExtraProperty('amount');
        $currency = $activity->getExtraProperty('currency');

        return e(trim((is_scalar($amount) ? (string) $amount : '').' '.(is_scalar($currency) ? (string) $currency : '')));
    }
}
