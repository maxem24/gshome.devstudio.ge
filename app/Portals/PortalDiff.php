<?php

namespace App\Portals;

use InvalidArgumentException;

/** Сравнение нашей копии с тем, что прочитано с портала, и принятие значений портала. */
final class PortalDiff
{
    /** Сравниваемые и принимаемые поля; photoCount только сравнивается. */
    public const array COMPARED = ['priceGel', 'priceUsd', 'currency', 'description', 'rooms', 'bedrooms', 'areaTotal', 'floor', 'floorsTotal'];

    public const string PHOTO_COUNT = 'photoCount';

    private const array FLOATS = ['priceGel', 'priceUsd', 'areaTotal'];

    private const array INTS = ['rooms', 'bedrooms', 'floor', 'floorsTotal'];

    /**
     * Расхождения только по полям, которые есть с обеих сторон (плюс число фото).
     * Значения в результате нормализованы.
     *
     * @return array<string, array{ours: mixed, portal: mixed}>
     */
    public static function between(ListingDraft $ours, PortalListing $portal): array
    {
        $diff = [];

        foreach (self::COMPARED as $field) {
            if (! array_key_exists($field, $portal->fields) || $portal->fields[$field] === null || $ours->{$field} === null) {
                continue;
            }

            $mine = self::normalize($field, $ours->{$field});
            $theirs = self::normalize($field, $portal->fields[$field]);

            if ($mine !== $theirs) {
                $diff[$field] = ['ours' => $mine, 'portal' => $theirs];
            }
        }

        $oursPhotos = count($ours->photoUrls);
        if ($oursPhotos !== $portal->photoCount) {
            $diff[self::PHOTO_COUNT] = ['ours' => $oursPhotos, 'portal' => $portal->photoCount];
        }

        return $diff;
    }

    /**
     * Новая копия с выбранными полями портала. Фото, адрес и прочее не меняются.
     *
     * @param  list<string>  $fields
     *
     * @throws InvalidArgumentException поле не из COMPARED (в том числе photoCount) или его нет на портале
     */
    public static function accept(ListingDraft $ours, PortalListing $portal, array $fields): ListingDraft
    {
        $values = get_object_vars($ours);

        foreach ($fields as $field) {
            if (! in_array($field, self::COMPARED, true)) {
                throw new InvalidArgumentException("Поле «{$field}» нельзя принять с портала.");
            }
            if (! isset($portal->fields[$field])) {
                throw new InvalidArgumentException("На портале нет поля «{$field}».");
            }

            $values[$field] = self::normalize($field, $portal->fields[$field]);
        }

        return new ListingDraft(...$values);
    }

    private static function normalize(string $field, mixed $value): float|int|string
    {
        return match (true) {
            in_array($field, self::FLOATS, true) => round((float) $value, 2),
            in_array($field, self::INTS, true) => (int) $value,
            $field === 'currency' => strtoupper(trim((string) $value)),
            default => self::text((string) $value),
        };
    }

    /** Единые переводы строк, без пробелов в конце строк и по краям. */
    private static function text(string $value): string
    {
        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $value));

        return trim(implode("\n", array_map('rtrim', $lines)));
    }
}
