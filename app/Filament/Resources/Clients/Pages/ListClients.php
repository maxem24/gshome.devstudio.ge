<?php

namespace App\Filament\Resources\Clients\Pages;

use App\Filament\Resources\Clients\ClientResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;

class ListClients extends ListRecords
{
    protected static string $resource = ClientResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }

    /** С включённым фильтром эксклюзивов список — вкладка «Клиенты» раздела «Эксклюзив». */
    public function showsExclusives(): bool
    {
        return filter_var(data_get($this->tableFilters, 'exclusive.isActive'), FILTER_VALIDATE_BOOLEAN);
    }

    public function getTitle(): string|Htmlable
    {
        return $this->showsExclusives() ? __('gshome.crm.exclusive.nav') : parent::getTitle();
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->showsExclusives()
            ? new HtmlString(view('filament.partials.exclusive-tabs', ['active' => 'clients'])->render())
            : null;
    }
}
