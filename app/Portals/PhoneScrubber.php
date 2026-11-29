<?php

namespace App\Portals;

use App\Support\PhoneNumber;

/** Вырезает телефоны из текста объявления: чужой номер в описании не должен уйти на портал. */
final class PhoneScrubber
{
    /**
     * Разделители внутри номера: пробел, таб, «-», «.», «/» и скобки — «(555) 12-34-56», «555/12/34/56».
     * Без перевода строки: номер не склеивается через абзацы.
     */
    private const SEP = '[ \t\-.\/()]*';

    /**
     * @param  list<string>  $knownE164  номера собственника и копий: вырезаются в любой записи (городские тоже)
     */
    public static function scrub(string $text, array $knownE164 = []): string
    {
        $sep = self::SEP;
        $prefix = "(?:(?:\\+|00)?\\(?995\\)?{$sep})";
        $patterns = [
            // любой номер с кодом страны: 9 цифр после 995
            "/(?<!\\d){$prefix}\\d(?:{$sep}\\d){8}(?!\\d)/u",
            // мобильный без кода: 5xx xxx xxx в любой раскладке; «(» перед кодом оператора уходит вместе с номером
            "/(?<!\\d)\\(?5\\d{2}(?:{$sep}\\d){6}(?!\\d)/u",
        ];

        foreach ($knownE164 as $e164) {
            $digits = substr(preg_replace('/\D/', '', $e164) ?? '', -9);
            if (strlen($digits) === 9) {
                $patterns[] = "/(?<!\\d){$prefix}?\\(?".implode($sep, str_split($digits)).'(?!\\d)/u';
            }
        }

        $out = preg_replace($patterns, '', $text) ?? $text;
        // Убираем дыры от вырезанного: двойные пробелы и хвостовые пробелы строк.
        $out = preg_replace('/[ \t]{2,}/u', ' ', $out) ?? $out;
        $out = preg_replace('/[ \t]+(?=\R|$)/u', '', $out) ?? $out;

        return trim($out);
    }

    /** E.164 → 9 цифр без +995, как просят оба портала. Не грузинский или пустой номер — ''. */
    public static function nineDigits(?string $number): string
    {
        $e164 = PhoneNumber::tryNormalize($number);

        return $e164 === null ? '' : substr($e164, 4);
    }
}
