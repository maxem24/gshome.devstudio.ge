<?php

namespace App\Portals;

use App\Access\OrgAccess;
use App\Enums\Role;
use App\Models\PortalPublication;
use App\Models\User;
use App\RealEstate\Listing;

/**
 * «Наша публикация»: объявление, которое скрапер Real Estate подобрал с портала, — это то,
 * что мы сами выложили. Сверка по паре (source ↔ портал, external_id ↔ external_number);
 * в счёт идут только живые публикации (published и unknown — повтор мог уже выйти на портал).
 */
final class OwnedListings
{
    /** Значения `source` в Real Estate → наш портал. Неизвестный источник — не наше. */
    private const SOURCES = [
        'myhome_ge' => Portal::MyHome,
        'ss_ge' => Portal::SsGe,
    ];

    public function find(Listing $listing, User $viewer): ?PortalPublication
    {
        return $this->forListings([$listing], $viewer)[$listing->id] ?? null;
    }

    /**
     * Одним запросом на страницу выдачи. Публикация видна, если её автор (владелец учётки, с которой выложено) —
     * из компании, чьих людей смотрящий видит по имени (своя и с обменом); владелец группы видит все.
     *
     * @param  iterable<Listing>  $listings
     * @return array<int, PortalPublication> id объявления ⇒ наша публикация
     */
    public function forListings(iterable $listings, User $viewer): array
    {
        /** @var array<string, list<string>> $wanted портал ⇒ номера */
        $wanted = [];
        $candidates = [];
        foreach ($listings as $l) {
            $portal = self::SOURCES[$l->source] ?? null;
            if ($portal === null || $l->externalId === null) {
                continue;
            }
            $wanted[$portal->value][] = $l->externalId;
            $candidates[] = [$l->id, $portal->value, $l->externalId];
        }
        if ($candidates === []) {
            return [];
        }

        $rows = PortalPublication::query()
            ->whereIn('status', [PublicationStatus::Published->value, PublicationStatus::Unknown->value])
            ->where(function ($q) use ($wanted): void {
                foreach ($wanted as $portal => $numbers) {
                    $q->orWhere(fn ($w) => $w->where('portal', $portal)->whereIn('external_number', array_values(array_unique($numbers))));
                }
            })
            ->when($viewer->role !== Role::Owner, fn ($q) => $q->whereHas('user', fn ($u) => $u->whereIn('company_id', OrgAccess::identifiableCompanyIds($viewer))))
            ->with('pin')
            ->orderBy('id')
            ->get();

        $byKey = [];
        foreach ($rows as $row) {
            if ($row->pin !== null) {
                $byKey[$row->portal->value.'|'.$row->external_number] ??= $row;
            }
        }

        $found = [];
        foreach ($candidates as [$id, $portal, $number]) {
            if (isset($byKey["{$portal}|{$number}"])) {
                $found[$id] = $byKey["{$portal}|{$number}"];
            }
        }

        return $found;
    }
}
