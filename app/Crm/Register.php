<?php

namespace App\Crm;

use App\Access\OrgAccess;
use App\Enums\CommissionKind;
use App\Models\ListingPin;
use App\Models\PortalPublication;
use App\Models\User;
use App\Portals\Portal;
use App\Portals\PublicationStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Реестр объектов в работе (спека 2026-12-15-agreements-register): строка — участие агента в объекте.
 * Видимость — OrgAccess через ListingPin::visibleTo: агент — свои, тимлид — свои и своих людей,
 * владелец — всех. Экран и выгрузка в Excel берут строки отсюда.
 */
final class Register
{
    public const TIMEZONE = 'Asia/Tbilisi';

    /**
     * @param  array{from?: ?string, until?: ?string, agent?: ?int}  $filters  даты — взятия в работу, по Тбилиси
     * @return Builder<ListingPin>
     */
    public static function query(User $viewer, array $filters = []): Builder
    {
        $query = ListingPin::query()
            ->visibleTo($viewer)
            ->where('listing_pins.status', ListingPin::ACTIVE)
            ->with([
                'object',
                'holder.company',
                'publications' => fn ($q) => $q->with('user')->orderBy('id'),
            ]);

        if (filled($filters['from'] ?? null)) {
            $query->where('listing_pins.created_at', '>=', Carbon::parse((string) $filters['from'], self::TIMEZONE)->startOfDay()->utc());
        }
        if (filled($filters['until'] ?? null)) {
            $query->where('listing_pins.created_at', '<', Carbon::parse((string) $filters['until'], self::TIMEZONE)->addDay()->startOfDay()->utc());
        }
        if (filled($filters['agent'] ?? null)) {
            $query->where('listing_pins.user_id', (int) $filters['agent']);
        }

        return $query;
    }

    /**
     * Порядок групп у руководителя: выше объект с самым свежим взятием в работу среди видимых ему участий,
     * при равенстве — номер объекта; строки объекта идут подряд.
     * Подзапрос — query builder с псевдонимом: SoftDeletes модели подставил бы «listing_pins.deleted_at» внешней таблицы.
     *
     * @param  Builder<ListingPin>  $query
     * @return Builder<ListingPin>
     */
    public static function groupOrder(Builder $query, User $viewer): Builder
    {
        $latest = DB::table('listing_pins as lp2')
            ->selectRaw('max(lp2.created_at)')
            ->whereColumn('lp2.object_id', 'listing_pins.object_id')
            ->where('lp2.status', ListingPin::ACTIVE)
            ->whereNull('lp2.deleted_at')
            ->whereIn('lp2.user_id', OrgAccess::visibleUsers($viewer)->select('id'));

        return $query->orderByDesc($latest)->orderByDesc('listing_pins.object_id');
    }

    /** Взят в работу — первое участие объекта; по участию — своя дата. */
    public static function takenAt(ListingPin $pin): ?CarbonInterface
    {
        return $pin->created_at?->copy()->setTimezone(self::TIMEZONE);
    }

    /** Выложено на портал — первая публикация этого участия, которая дошла до портала. */
    public static function publishedAt(ListingPin $pin): ?CarbonInterface
    {
        $first = self::live($pin)->min(fn (PortalPublication $p): ?int => $p->published_at?->getTimestamp());

        return $first === null ? null : Carbon::createFromTimestamp($first, self::TIMEZONE);
    }

    /**
     * Наши публикации на портале: номер, ссылка, цена, кто выложил.
     *
     * @return list<array{number: string, url: ?string, price: ?string, by: ?string}>
     */
    public static function postings(ListingPin $pin, Portal $portal): array
    {
        return self::live($pin)
            ->filter(fn (PortalPublication $p): bool => $p->portal === $portal)
            ->map(fn (PortalPublication $p): array => [
                'number' => (string) ($p->external_number ?? $p->external_id),
                'url' => $p->external_url,
                'price' => self::publicationPrice($p),
                'by' => $p->user?->name,
            ])
            ->values()
            ->all();
    }

    public static function ownerPrice(ListingPin $pin): ?string
    {
        return self::money($pin->owner_price, $pin->owner_currency ?? $pin->agreed_currency);
    }

    public static function agreedPrice(ListingPin $pin): ?string
    {
        return self::money($pin->agreed_price, $pin->agreed_currency);
    }

    /** Тип договора как в таблице клиента: «100%», «6 мес. 50%», «400 ₾», свободный текст. */
    public static function commission(ListingPin $pin): ?string
    {
        if ($pin->commission_kind === null) {
            return null;
        }

        return match ($pin->commission_kind) {
            CommissionKind::Percent => $pin->commission_percent.'%',
            CommissionKind::PercentMonths => __('gshome.register.months_percent', ['months' => $pin->commission_months, 'percent' => $pin->commission_percent]),
            CommissionKind::Fixed => self::money($pin->commission_amount, $pin->agreed_currency),
            CommissionKind::Other => $pin->commission_note,
        };
    }

    /** Адрес агента; не заполнен — адрес исходного объявления. */
    public static function address(ListingPin $pin): ?string
    {
        return $pin->register_address ?? $pin->object?->address;
    }

    /**
     * Строка для Excel: одна на участие, данные объекта повторяются — файл можно фильтровать.
     *
     * @return list<string|int|null>
     */
    public static function exportRow(ListingPin $pin): array
    {
        $object = $pin->object;
        $join = fn (array $items, string $key): ?string => $items === [] ? null : implode(', ', array_filter(array_column($items, $key)));
        $myhome = self::postings($pin, Portal::MyHome);
        $ss = self::postings($pin, Portal::SsGe);

        return [
            $pin->object_id,
            self::takenAt($pin)?->format('d.m.Y'),
            self::publishedAt($pin)?->format('d.m.Y'),
            $join($myhome, 'number'),
            $join($ss, 'number'),
            $object?->external_id,
            $object?->owner_phone,
            $object?->address,
            self::address($pin),
            self::ownerPrice($pin),
            self::agreedPrice($pin),
            self::commission($pin),
            $pin->holder?->name,
            $pin->holder?->company?->name,
            $join($myhome, 'by'),
            $join($ss, 'by'),
        ];
    }

    /** @return list<string> */
    public static function exportHeader(): array
    {
        return array_map(fn (string $key): string => __('gshome.register.columns.'.$key), [
            'object', 'taken_at', 'published_at', 'myhome', 'ss', 'owner_listing', 'owner_phone',
            'listing_address', 'address', 'owner_price', 'agreed_price', 'commission', 'agent', 'company',
            'myhome_by', 'ss_by',
        ]);
    }

    /** @return Collection<int, PortalPublication> */
    private static function live(ListingPin $pin): Collection
    {
        return $pin->publications->filter(
            fn (PortalPublication $p): bool => $p->published_at !== null
                && in_array($p->status, [PublicationStatus::Published, PublicationStatus::Unknown], true),
        )->values();
    }

    private static function publicationPrice(PortalPublication $p): ?string
    {
        $currency = ($p->payload['currency'] ?? null) === 'GEL' ? 'GEL' : 'USD';
        $amount = $currency === 'GEL' ? ($p->payload['priceGel'] ?? null) : ($p->payload['priceUsd'] ?? null);

        return is_numeric($amount) ? self::money((string) $amount, $currency) : null;
    }

    private static function money(mixed $amount, ?string $currency): ?string
    {
        if (! is_numeric($amount)) {
            return null;
        }
        $sign = $currency === 'GEL' ? '₾' : '$';

        return rtrim(rtrim(number_format((float) $amount, 2, '.', ' '), '0'), '.').' '.$sign;
    }
}
