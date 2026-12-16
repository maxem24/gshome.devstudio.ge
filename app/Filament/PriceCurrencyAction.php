<?php

namespace App\Filament;

use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;

/** Кнопка в шапке экранов с ценами: переключить валюту на другую (решение 17.12.2026). */
final class PriceCurrencyAction
{
    public static function make(): Action
    {
        $toGel = fn (): bool => (Auth::user()->price_currency ?? 'USD') !== 'GEL';

        return Action::make('priceCurrency')
            ->label(fn (): string => __($toGel() ? 'gshome.price.show_gel' : 'gshome.price.show_usd'))
            ->icon(Heroicon::OutlinedCurrencyDollar)
            ->color('gray')
            ->url(fn (): string => route('price.currency', ['currency' => $toGel() ? 'GEL' : 'USD']))
            ->postToUrl();
    }
}
