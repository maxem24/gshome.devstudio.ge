<div>
    @if ($this->show())
        <x-filament::section>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <span>{{ __('gshome.telegram.banner.text') }}</span>
                <x-filament::button
                    tag="a"
                    :href="\App\Filament\Pages\MyTelegram::getUrl()"
                    >{{ __('gshome.telegram.banner.action') }}</x-filament::button
                >
            </div>
        </x-filament::section>
    @endif
</div>
