<?php

namespace App\RealEstate;

use App\Access\OrgAccess;
use App\Crm\Journal;
use App\Enums\Role;
use App\Models\ListingObject;
use App\Models\ListingPhone;
use App\Models\User;
use App\Support\PhoneNumber;

/**
 * Полные номера вместо маски «568303***». MyHome открывает номер только человеку (reCAPTCHA, её не обходим):
 * агент открывает его на сайте и один раз вписывает в карточку, дальше номер видят все, кому доступно объявление.
 */
final class RevealedPhones
{
    /** Вписанный номер; null — его нет, Real Estate знает номер сам или маска с тех пор стала другой. */
    public function for(Listing $listing): ?ListingPhone
    {
        if ($listing->dialPhone() !== null || ($listing->contactPhone !== null && ! self::isMasked($listing->contactPhone))) {
            return null;
        }
        $row = ListingPhone::query()->with('user')->where('listing_id', $listing->id)->first();

        return $row !== null && ($listing->contactPhone === null || self::matches($listing->contactPhone, $row->phone_e164)) ? $row : null;
    }

    public static function isMasked(?string $phone): bool
    {
        return $phone !== null && preg_match('/\d.*[*xX•]/u', $phone) === 1;
    }

    /** Открытые цифры маски стоят в номере на тех же местах. */
    public static function matches(string $mask, string $e164): bool
    {
        $pattern = (string) preg_replace('/[^\d*]/', '', (string) preg_replace('/[xX•]/u', '*', $mask));
        $number = (string) preg_replace('/\D/', '', $e164);
        if (strlen($pattern) < strlen($number)) {
            $number = (string) preg_replace('/^995/', '', $number);
            $pattern = ltrim($pattern, '0');
        }

        return preg_match('/^'.str_replace('*', '\d', $pattern).'$/', $number) === 1;
    }

    /** @return bool false — номер не разобран или не подходит к маске */
    public function save(int $listingId, string $mask, string $raw, User $author): bool
    {
        $phone = PhoneNumber::tryNormalize($raw);
        if ($phone === null || ! self::isMasked($mask) || ! self::matches($mask, $phone)) {
            return false;
        }

        ListingPhone::query()->updateOrCreate(['listing_id' => $listingId], ['phone_e164' => $phone, 'user_id' => $author->id]);
        // «Драйв» берёт номер из снимка объекта: не ждём следующей сверки.
        ListingObject::query()->where('listing_id', $listingId)->where('status', '!=', ListingObject::CLOSED)->update(['owner_phone' => $phone]);
        // Самого номера в журнале нет.
        Journal::record(Journal::LISTING_PHONE_ADDED, null, ['listing_id' => $listingId], $author);

        return true;
    }

    /** Кто вписал; имя — только если смотрящий вправе видеть людей этой компании. */
    public static function authorLine(ListingPhone $row, User $viewer): string
    {
        $author = $row->user;
        $visible = $author !== null && ($author->is($viewer) || $viewer->role === Role::Owner
            || in_array($author->company_id, OrgAccess::identifiableCompanyIds($viewer), true));

        return $visible
            ? __('gshome.listings.phone.added_by', ['name' => $author->name])
            : __('gshome.listings.phone.added');
    }
}
