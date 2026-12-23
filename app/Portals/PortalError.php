<?php

namespace App\Portals;

use App\Models\PortalPublication;

/**
 * Тексты отказов порталов на языке читателя. Строка публикации хранит error (по-русски, для журнала и логов) и,
 * для известного отказа, error_code: ключ перевода и параметры. Показ — карточка, колокольчик, всплывающие
 * уведомления — идёт только через display(): код есть — переводим, нет — свободный текст как есть.
 */
final class PortalError
{
    /** Префикс ключей с названиями полей для параметров-списков. */
    private const FIELD_KEYS = 'gshome.portals.errors.field.';

    /** Ключи отказа «на счёте портала нет денег» (ss.ge: бесплатный лимит исчерпан). */
    public const NO_MONEY_KEYS = ['gshome.portals.errors.ssge_limit', 'gshome.portals.errors.ssge_limit_reason'];

    /** Ключи отказа «собственник снял объявление на сайте» (PublishAfterRefresh). */
    public const REMOVED_KEYS = ['gshome.portals.errors.listing_removed', 'gshome.portals.errors.listing_removed_no_time'];

    /**
     * Текст по ключу. Параметр-список — ключи полей (gshome.portals.errors.field.*): переводятся и склеиваются.
     *
     * @param  array<string, mixed>  $params
     */
    public static function text(string $key, array $params = [], ?string $locale = null): string
    {
        $replace = [];
        foreach ($params as $name => $value) {
            $replace[$name] = is_array($value)
                ? implode(', ', array_map(fn (mixed $field): string => __(self::FIELD_KEYS.(is_scalar($field) ? (string) $field : ''), [], $locale), $value))
                : (is_scalar($value) ? (string) $value : '');
        }

        return __($key, $replace, $locale);
    }

    /**
     * Текст ошибки для показа: по коду — на языке $locale (null — текущий), иначе запасной текст.
     *
     * @param  ?array<string, mixed>  $code  {key, params} из error_code
     */
    public static function display(?array $code, ?string $fallback, ?string $locale = null): ?string
    {
        $key = $code['key'] ?? null;
        if (! is_string($key) || $key === '') {
            return $fallback;
        }
        $params = is_array($code['params'] ?? null) ? $code['params'] : [];
        $text = self::text($key, $params, $locale);

        // Ключа в файлах перевода нет (переименовали) — лучше прежний текст, чем сам ключ.
        return $text === $key ? $fallback : $text;
    }

    /** Текст ошибки строки на языке $locale. */
    public static function ofRow(PortalPublication $row, ?string $locale = null): ?string
    {
        return self::display($row->error_code, $row->error, $locale);
    }

    /**
     * «На счёте портала нет денег»: ss.ge отказал по бесплатному лимиту (limit) или MyHome держит объявление
     * неоплаченным (unpaid). Только по коду и статусу, не по тексту. Пока идёт задание — null.
     *
     * @return 'limit'|'unpaid'|null
     */
    public static function noMoney(PortalPublication $row): ?string
    {
        if ($row->action !== null) {
            return null;
        }
        if (in_array($row->error_code['key'] ?? null, self::NO_MONEY_KEYS, true)) {
            return 'limit';
        }
        if ($row->status === PublicationStatus::Published && ($row->portal_state['status'] ?? null) === 'unpaid') {
            return 'unpaid';
        }

        return null;
    }
}
