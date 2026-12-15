{{-- Переключатель раздела «Эксклюзив»: клиенты (список клиентов с фильтром) и объекты («Мои объекты» с ?exclusive=1). --}}
{{-- Пустой блок справа держит вкладки слева на обоих экранах; полоса вкладок по ширине содержимого. --}}
<div style="display: flex; justify-content: space-between">
    <x-filament::tabs style="margin-inline: 0">
        <x-filament::tabs.item
            tag="a"
            :href="\App\Filament\Resources\Clients\ClientResource::exclusiveUrl()"
            :active="$active === 'clients'"
            icon="heroicon-o-user-group"
        >
            {{ __('gshome.crm.exclusive.tab_clients') }}
        </x-filament::tabs.item>
        <x-filament::tabs.item
            tag="a"
            :href="\App\Filament\Pages\MyObjects::getUrl(['exclusive' => 1])"
            :active="$active === 'objects'"
            icon="heroicon-o-home-modern"
        >
            {{ __('gshome.crm.exclusive.tab_objects') }}
        </x-filament::tabs.item>
    </x-filament::tabs>
    <div></div>
</div>
