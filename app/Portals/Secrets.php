<?php

namespace App\Portals;

/**
 * Единственное место, где из данных портала вычищаются секреты (ответы порталов, payload публикации).
 * Ключ сравнивается без регистра, «_» и «-», по вхождению: idToken, csrf_token, X-Api-Key, Set-Cookie.
 * Значения не смотрим: «password» в тексте описания — это текст, а не секрет.
 */
final class Secrets
{
    private const WORDS = ['token', 'authorization', 'password', 'secret', 'apikey', 'cookie', 'privatekey'];

    /**
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    public static function scrub(array $data): array
    {
        $clean = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && self::isSecret($key)) {
                continue;
            }
            $clean[$key] = is_array($value) ? self::scrub($value) : $value;
        }

        return $clean;
    }

    private static function isSecret(string $key): bool
    {
        $normalized = strtolower(str_replace(['_', '-'], '', $key));
        foreach (self::WORDS as $word) {
            if (str_contains($normalized, $word)) {
                return true;
            }
        }

        return false;
    }
}
