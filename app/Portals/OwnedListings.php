<?php

namespace App\Portals;

use App\Access\OrgAccess;
use App\Enums\Role;
use App\Enums\SellerCategory;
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
        $keys = [];
        foreach ($listings as $l) {
            $keys[$l->id] = self::key($l->source, $l->externalId);
        }
        $ours = $this->byKeys($keys, $viewer);

        return array_filter(array_map(fn (?string $key): ?PortalPublication => $key === null ? null : ($ours[$key] ?? null), $keys));
    }

    /**
     * Наши публикации среди самих объявлений и копий в их группах дублей. Площадка и номер совпали — это мы и
     * выложили, а не «возможно, та же квартира» (решение 26.12.2026).
     *
     * @param  iterable<Listing>  $listings
     * @param  ?User  $viewer  null — без оглядки на права: для расчётов, не для показа
     * @return array<string, PortalPublication> key() ⇒ наша публикация
     */
    public function withCopies(iterable $listings, ?User $viewer): array
    {
        $keys = [];
        foreach ($listings as $l) {
            $keys[] = self::key($l->source, $l->externalId);
            foreach ($l->clusterListings as $member) {
                $keys[] = self::memberKey($member);
            }
        }

        return $this->byKeys($keys, $viewer);
    }

    /** Есть ли объявление собственника — само или копия. Наше не в счёт: ss.ge и его помечает «собственник». */
    public function fromOwner(Listing $listing): bool
    {
        return self::ownerPresent($listing, $this->withCopies([$listing], null));
    }

    /** @param  array<string, PortalPublication>  $ours  из withCopies() */
    public static function ownerPresent(Listing $listing, array $ours): bool
    {
        if ($listing->sellerCategory === SellerCategory::Owner && ! isset($ours[self::key($listing->source, $listing->externalId) ?? ''])) {
            return true;
        }
        foreach ($listing->clusterListings as $member) {
            if (($member['seller_category'] ?? null) === SellerCategory::Owner && ! isset($ours[self::memberKey($member) ?? ''])) {
                return true;
            }
        }

        return false;
    }

    /** Площадка и номер — вместе: номера MyHome и ss.ge друг с другом не сравниваем. */
    public static function key(string $source, ?string $number): ?string
    {
        $portal = self::SOURCES[$source] ?? null;

        return $portal === null || $number === null ? null : $portal->value.'|'.$number;
    }

    /** @param  array<string, mixed>  $member  строка Listing::$clusterListings: номера у неё нет, он — в ссылке */
    public static function memberKey(array $member): ?string
    {
        return self::key((string) $member['source'], Listing::numberFromUrl($member['source_url'] ?? null));
    }

    /**
     * @param  array<int, ?string>  $keys
     * @return array<string, PortalPublication>
     */
    private function byKeys(array $keys, ?User $viewer): array
    {
        /** @var array<string, list<string>> $wanted портал ⇒ номера */
        $wanted = [];
        foreach (array_unique(array_filter($keys)) as $key) {
            [$portal, $number] = explode('|', $key, 2);
            $wanted[$portal][] = $number;
        }
        if ($wanted === []) {
            return [];
        }

        $rows = PortalPublication::query()
            ->whereIn('status', [PublicationStatus::Published->value, PublicationStatus::Unknown->value])
            ->where(function ($q) use ($wanted): void {
                foreach ($wanted as $portal => $numbers) {
                    $q->orWhere(fn ($w) => $w->where('portal', $portal)->whereIn('external_number', $numbers));
                }
            })
            ->when($viewer !== null && $viewer->role !== Role::Owner, fn ($q) => $q->whereHas('user', fn ($u) => $u->whereIn('company_id', OrgAccess::identifiableCompanyIds($viewer))))
            ->with('pin')
            ->orderBy('id')
            ->get();

        $byKey = [];
        foreach ($rows as $row) {
            if ($row->pin !== null) {
                $byKey[$row->portal->value.'|'.$row->external_number] ??= $row;
            }
        }

        return $byKey;
    }
}
