<?php

namespace App\Filament\Forms;

use App\Enums\CommissionKind;
use App\Enums\Direction;
use App\Models\ListingPin;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;

/** «Сотрудничество» с собственником: цена договора и комиссия — одни поля в «Драйве» и в окне публикации. */
final class CooperationFields
{
    /**
     * @param  bool  $required  окно публикации: без договора не публикуем (решение 26.12.2026)
     * @return list<Component>
     */
    public static function make(bool $required = false): array
    {
        $currencies = array_combine(config('crm.currencies'), config('crm.currencies'));
        $kind = fn (Get $get): ?string => CommissionKind::valueOf($get('commission_kind'));

        return [
            TextInput::make('agreed_price')->label(__('gshome.register.columns.agreed_price'))->numeric()->minValue(0.01)
                ->required(fn (Get $get): bool => $required || filled($get('commission_kind'))),
            Select::make('agreed_currency')->label(__('gshome.crm.pins.agreed_currency'))->options($currencies)
                ->required(fn (Get $get): bool => $required || filled($get('agreed_price'))),
            Select::make('commission_kind')->label(__('gshome.register.columns.commission'))->options(CommissionKind::class)->live()
                ->required(fn (Get $get): bool => $required || filled($get('agreed_price'))),
            TextInput::make('commission_percent')->label(__('gshome.crm.pins.commission_percent'))->numeric()->minValue(1)->maxValue(100)
                ->visible(fn (Get $get): bool => in_array($kind($get), ['percent', 'percent_months'], true))->required(),
            TextInput::make('commission_months')->label(__('gshome.crm.pins.commission_months'))->numeric()->minValue(1)
                ->visible(fn (Get $get): bool => $kind($get) === 'percent_months')->required(),
            TextInput::make('commission_amount')->label(__('gshome.crm.pins.commission_amount'))->numeric()->minValue(0.01)
                ->visible(fn (Get $get): bool => $kind($get) === 'fixed')->required(),
            TextInput::make('commission_note')->label(__('gshome.crm.pins.commission_note'))->maxLength(100)
                ->visible(fn (Get $get): bool => $kind($get) === 'other')->required(),
        ];
    }

    /** @return array<string, mixed> */
    public static function state(ListingPin $pin): array
    {
        return [
            'agreed_price' => $pin->agreed_price,
            'agreed_currency' => $pin->agreed_currency ?? ($pin->direction === Direction::Rent ? 'GEL' : 'USD'),
            'commission_kind' => $pin->commission_kind?->value,
            'commission_percent' => $pin->commission_percent,
            'commission_months' => $pin->commission_months,
            'commission_amount' => $pin->commission_amount,
            'commission_note' => $pin->commission_note,
        ];
    }
}
