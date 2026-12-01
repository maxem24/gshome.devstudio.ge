<x-filament-panels::page>
    @php ($user = $this->viewer()->fresh())
    <x-filament::section>
        <x-slot name="heading">
            {{ __('gshome.telegram.my.title') }}
        </x-slot>

        <div class="grid gap-4">
            <p class="text-sm text-gray-500">{{ __('gshome.telegram.my.intro') }}</p>

            @if ($user->telegram_chat_id !== null)
                <p role="status">
                    {{ __('gshome.telegram.my.linked') }}
                    @if ($user->telegram_username)
                        <strong>&#64;{{ $user->telegram_username }}</strong>
                    @endif
                    @if ($user->telegram_linked_at)
                        · {{ $user->telegram_linked_at->timezone(config('crm.timezone'))->format('d.m.Y H:i') }}
                    @endif
                </p>
                <div>
                    <x-filament::button
                        color="danger"
                        outlined
                        wire:click="unlink"
                        wire:confirm="{{ __('gshome.telegram.my.unlink_confirm') }}"
                        >{{ __('gshome.telegram.my.unlink') }}</x-filament::button
                    >
                </div>
            @else
                <p role="status">{{ __('gshome.telegram.my.not_linked') }}</p>
                <div>
                    <x-filament::button
                        wire:click="link"
                        >{{ __('gshome.telegram.my.link') }}</x-filament::button
                    >
                </div>
                @if ($linkUrl)
                    <p class="text-sm">
                        {{ __('gshome.telegram.my.link_ready') }}
                        <a
                            class="text-primary-600 underline"
                            href="{{ $linkUrl }}"
                            target="_blank"
                            rel="noopener"
                            >{{ $linkUrl }}</a
                        >
                    </p>
                @endif
            @endif
        </div>
    </x-filament::section>
</x-filament-panels::page>
