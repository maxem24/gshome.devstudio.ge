<?php

namespace App\Filament\Forms;

use App\Crm\ClientPlaces;
use Filament\Forms\Components\Field;

/**
 * «Где ищет» клиента окном как на MyHome (решение 17.12.2026). Состояние — ключи ClientPlaces:
 * `s:{id}` микрорайон, `d:{id}` район без микрорайонов; город — только Тбилиси, как и раньше.
 */
class PlacePicker extends Field
{
    protected string $view = 'filament.forms.place-picker';

    protected function setUp(): void
    {
        parent::setUp();
        $this->default([]);
        // Из браузера приходит что угодно: оставляем только известные места.
        $this->dehydrateStateUsing(fn (mixed $state): array => array_values(array_intersect(
            array_map('strval', (array) $state),
            array_keys(ClientPlaces::options()),
        )));
    }

    /** @return list<string> подписи выбранных мест */
    public function getChosenLabels(): array
    {
        $options = ClientPlaces::options();

        return array_values(array_filter(array_map(fn (mixed $k): ?string => $options[(string) $k] ?? null, (array) $this->getState())));
    }
}
