<?php

namespace App\Telegram\Messages;

use App\Models\Company;
use App\Models\Deal;
use App\Models\TelegramMessage;
use App\Models\Viewing;
use App\RealEstate\Exceptions\RealEstateException;
use App\RealEstate\Listing;
use App\RealEstate\RealEstateClient;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\App;

/**
 * Карточка встречи по формату агентства (13_Процесс_агентов.md § 3). Подписи полей грузинские всегда,
 * остальное — на языке чата компании. Свободный текст (заметки) сюда не попадает.
 */
final class ViewingCard
{
    /** Сколько раз Real Estate может не ответить, прежде чем карточка уйдёт без адреса и телефона объекта. */
    public const MAX_API_FAILURES = 3;

    /**
     * @throws RealEstateException Real Estate недоступен: очередь повторит (счётчик — в `$row->api_failures`)
     */
    public static function render(Viewing $v, Company $c, ?CarbonInterface $from = null, ?TelegramMessage $row = null): ?string
    {
        $deal = $v->deal;
        if ($deal === null || $deal->pin === null) {
            return null;
        }

        $listing = self::listing($deal->pin->listing_id, $c, $row);
        $lines = self::contactLines($listing, $deal);

        $address = $listing?->address;
        if ($address !== null && trim($address) !== '') {
            $lines[] = 'მის: '.e(trim($address));
        }

        $lines[] = 'დრო: '.self::time($v->scheduled_at);

        // Доля партнёра известна только после победы: до неё — одна цена.
        if ($deal->partner_user_id !== null && $deal->price !== null) {
            $lines[] = 'თან: '.e(self::amount($deal->price).($deal->partner_share !== null ? '/'.self::amount($deal->partner_share) : ''));
        }

        if ($deal->partner !== null) {
            $lines[] = '+ '.e($deal->partner->name);
        }

        return implode("\n", $lines);
    }

    /**
     * Телефоны сторон по формату агентства: собственник и клиент.
     *
     * @return list<string>
     */
    public static function contactLines(?Listing $listing, Deal $deal): array
    {
        $lines = [];
        $owner = $listing?->contactPhoneE164;
        if ($owner !== null && $owner !== '') {
            $lines[] = 'მეპ: '.e(self::phone($owner));
        }

        $client = $deal->client?->phone_e164;
        if ($client !== null && $client !== '') {
            $lines[] = 'კლი: '.e(self::phone($client));
        }

        return $lines;
    }

    /** @throws RealEstateException как и в карточке показа */
    public static function listingFor(int $id, Company $c, ?TelegramMessage $row): ?Listing
    {
        return self::listing($id, $c, $row);
    }

    public static function time(CarbonInterface $at): string
    {
        return $at->copy()->timezone(config()->string('crm.timezone'))->format('d.m, H:i');
    }

    private static function listing(int $id, Company $c, ?TelegramMessage $row): ?Listing
    {
        if ($row !== null && $row->api_failures >= self::MAX_API_FAILURES) {
            return null;
        }

        $previous = App::getLocale();
        App::setLocale($c->telegram_locale);

        try {
            return app(RealEstateClient::class)->listing($id);
        } catch (RealEstateException $e) {
            if ($row === null) {
                return null;
            }
            $row->forceFill(['api_failures' => $row->api_failures + 1])->save();
            // Последняя попытка: лучше карточка без адреса, чем потерянная — очередь больше не повторит.
            if ($row->api_failures >= self::MAX_API_FAILURES) {
                return null;
            }

            throw $e;
        } finally {
            App::setLocale($previous);
        }
    }

    private static function phone(string $e164): string
    {
        return str_starts_with($e164, '+995') ? substr($e164, 4) : $e164;
    }

    private static function amount(string $value): string
    {
        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }
}
