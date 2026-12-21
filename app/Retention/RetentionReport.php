<?php

namespace App\Retention;

use App\Models\Client;
use App\Models\ListingObject;
use App\Models\ListingPin;
use App\Models\RetentionCheck;
use App\RealEstate\Exceptions\RealEstateException;
use App\RealEstate\RealEstateClient;
use Carbon\CarbonImmutable;

/**
 * Что было бы, если бы все промолчали. Только читает: ни вопросов, ни отметок.
 *
 * До включения вопросов считаем по настоящим датам (день включения ещё не наступил), а про объект без проверки
 * судим по базе Real Estate: карточки нет — вероятно, снято. Активным оттуда верим только MyHome: за снятыми на ss.ge
 * база с декабря 2026 не следит. С включёнными вопросами верим только проверке на сайтах.
 */
final class RetentionReport
{
    public const GROUPS = ['delete', 'lead', 'stay', 'protected', 'no_tag', 'unknown'];

    public function __construct(
        private readonly RetentionScan $scan,
        private readonly RetentionPolicy $policy,
        private readonly RetentionChecks $checks,
        private readonly RealEstateClient $client,
    ) {}

    /** @return list<array{type: string, id: int, listing_id: ?int, title: ?string, due: string, group: string, protections: list<string>, people: string, status: ?string}> */
    public function rows(): array
    {
        $now = CarbonImmutable::now(config('crm.timezone'));
        $asking = RetentionMode::current() === RetentionMode::ASK;
        $notBefore = $asking ? RetentionMode::askedSince() : null;
        $pins = $this->scan->pins($now, $notBefore);
        $cards = $asking || $pins->isEmpty() ? [] : $this->client->listingsByIds($pins->pluck('listing_id')->map(fn ($id): int => (int) $id)->unique()->values()->all());
        $open = RetentionCheck::query()->open()->get()->keyBy(fn (RetentionCheck $c): string => $c->subject_type.$c->subject_id);

        $rows = [];
        foreach ($pins->concat($this->scan->clients($now, $notBefore)) as $record) {
            $protections = $this->policy->protections($record);
            $isPin = $record instanceof ListingPin;
            $check = $open->get(RetentionCheck::typeOf($record).$record->id);
            $rows[] = [
                'type' => RetentionCheck::typeOf($record),
                'id' => $record->id,
                'listing_id' => $isPin ? $record->listing_id : null,
                'title' => $isPin ? $record->object?->title : null,
                'due' => (string) $this->policy->dueAt($record, $notBefore)?->format('d.m.Y'),
                'group' => match (true) {
                    $protections !== [] => 'protected',
                    $check !== null && $this->checks->isCandidate($check) => 'delete',
                    $check !== null && $check->snoozes >= (int) config('retention.max_snoozes') => 'lead',
                    $isPin => $this->site($record, $asking, $cards, $check),
                    $this->policy->needsTag($record) => 'no_tag',
                    default => 'delete',
                },
                'protections' => $protections,
                'people' => RetentionRecipients::responsible($record)->pluck('name')->implode(', '),
                'status' => $check?->status,
            ];
        }

        return $rows;
    }

    /** @return array{pins: int, objects: int, clients: int} закрытое и архивное: его срок решается на этапе 2 */
    public function closed(): array
    {
        return [
            'pins' => ListingPin::withTrashed()->where(fn ($q) => $q->where('status', ListingPin::CLOSED)->orWhereNotNull('deleted_at'))->count(),
            'objects' => ListingObject::query()->where('status', ListingObject::CLOSED)->count(),
            'clients' => Client::onlyTrashed()->count(),
        ];
    }

    /** @param  array<int, mixed>  $cards */
    private function site(ListingPin $pin, bool $asking, array $cards, ?RetentionCheck $check): string
    {
        // Старому ответу сайта не верим; если вопрос задан, берём последний ответ, как isCandidate.
        $checked = $pin->object?->site_checked_at;
        $fresh = $checked !== null && $checked->greaterThanOrEqualTo(now()->subHours((int) config('retention.site_fresh_hours')));
        $state = $check !== null || $fresh ? $pin->object?->site_state : null;
        if ($state === null && ! $asking) {
            $card = $cards[$pin->listing_id] ?? null;
            $state = match (true) {
                $card instanceof RealEstateException => null,
                $card === null => SiteState::Removed,
                $card->source === 'myhome_ge' => SiteState::Active,
                default => null,
            };
        }

        return match ($state) {
            SiteState::Removed => 'delete',
            SiteState::Active => 'stay',
            default => 'unknown',
        };
    }
}
