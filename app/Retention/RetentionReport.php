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
 * судим по базе Real Estate: карточки нет — вероятно, снято. С включёнными вопросами верим только проверке на сайтах.
 */
final class RetentionReport
{
    public const GROUPS = ['delete', 'stay', 'protected', 'no_tag', 'unknown'];

    public function __construct(
        private readonly RetentionScan $scan,
        private readonly RetentionPolicy $policy,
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
        $statuses = RetentionCheck::query()->open()->get()->keyBy(fn (RetentionCheck $c): string => $c->subject_type.$c->subject_id);

        $rows = [];
        foreach ($pins->concat($this->scan->clients($now, $notBefore)) as $record) {
            $protections = $this->policy->protections($record);
            $isPin = $record instanceof ListingPin;
            $rows[] = [
                'type' => RetentionCheck::typeOf($record),
                'id' => $record->id,
                'listing_id' => $isPin ? $record->listing_id : null,
                'title' => $isPin ? $record->object?->title : null,
                'due' => (string) $this->policy->dueAt($record, $notBefore)?->format('d.m.Y'),
                'group' => match (true) {
                    $protections !== [] => 'protected',
                    $isPin => $this->site($record, $asking, $cards),
                    $this->policy->needsTag($record) => 'no_tag',
                    default => 'delete',
                },
                'protections' => $protections,
                'people' => RetentionRecipients::responsible($record)->pluck('name')->implode(', '),
                'status' => $statuses->get(RetentionCheck::typeOf($record).$record->id)?->status,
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
    private function site(ListingPin $pin, bool $asking, array $cards): string
    {
        $state = $pin->object?->site_state;
        if ($state === null && ! $asking) {
            $card = $cards[$pin->listing_id] ?? null;
            $state = match (true) {
                $card instanceof RealEstateException => null,
                $card === null => SiteState::Removed,
                default => SiteState::Active,
            };
        }

        return match ($state) {
            SiteState::Removed => 'delete',
            SiteState::Active => 'stay',
            default => 'unknown',
        };
    }
}
