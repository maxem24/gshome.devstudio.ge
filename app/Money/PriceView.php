<?php

namespace App\Money;

use App\Models\ExchangeRate;

/**
 * Цена объявления для экрана (решение 17.12.2026). Крупно — сумма с портала в валюте,
 * выбранной сотрудником; под ней серым — пересчёт в другую валюту по курсу НБГ.
 * Если в выбранной валюте суммы на портале нет — крупно пересчёт с «≈» (`converted`),
 * а под ним — сумма с портала. Агент сразу видит, какая сумма из объявления, а какая — наша.
 */
final readonly class PriceView
{
    public function __construct(
        public string $main,
        public ?string $note,
        public bool $converted,
    ) {}

    public static function make(?float $usd, ?float $gel, bool $perMonth, string $currency, ?ExchangeRate $rate): self
    {
        $suffix = $perMonth ? ' '.__('gshome.price.per_month') : '';
        $wantGel = $currency === 'GEL';
        $own = $wantGel ? $gel : $usd;
        $other = $wantGel ? $usd : $gel;
        $r = $rate === null ? null : (float) $rate->rate;

        if ($own !== null) {
            $note = $r === null ? null : __('gshome.price.nbg_note', [
                'amount' => '≈ '.self::format($wantGel ? $own / $r : $own * $r, ! $wantGel),
                'rate' => self::rate($rate),
            ]);

            return new self(self::format($own, $wantGel).$suffix, $note, false);
        }

        if ($other === null) {
            return new self(__('gshome.price.none'), null, false);
        }
        if ($r === null) {
            // Курса ещё нет: показываем то, что есть на портале, без пересчёта.
            return new self(self::format($other, ! $wantGel).$suffix, null, false);
        }

        return new self(
            '≈ '.self::format($wantGel ? $other * $r : $other / $r, $wantGel).$suffix,
            __('gshome.price.portal_note', ['amount' => self::format($other, ! $wantGel), 'rate' => self::rate($rate)]),
            true,
        );
    }

    public static function format(float $amount, bool $gel): string
    {
        $n = number_format($amount, 0, '.', ' ');

        return $gel ? $n.' ₾' : '$'.$n;
    }

    private static function rate(ExchangeRate $rate): string
    {
        return '1 $ = '.rtrim(rtrim((string) $rate->rate, '0'), '.').' ₾, '.$rate->valid_on->format('d.m');
    }
}
