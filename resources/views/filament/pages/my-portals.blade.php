<x-filament-panels::page>
    <div @if ($this->anyChecking()) wire:poll.5s @endif class="grid gap-6 lg:grid-cols-2">
        <p class="text-sm text-gray-500 lg:col-span-2">{{ __('gshome.portals.my.intro') }}</p>

        @foreach ($this->cards() as $card)
            @php ($key = $card['portal']->value)
            <x-filament::section wire:key="portal-{{ $key }}">
                <x-slot name="heading">
                    {{ $card['name'] }}
                </x-slot>
                <x-slot name="afterHeader">
                    <span class="text-sm">
                        @if ($card['account'] === null)
                            {{ __('gshome.portals.my.not_connected') }}
                        @else
                            {{ $card['status'] }}
                            @if ($card['account']->status->value === 'ok' && $card['checkedAt'])
                                · {{ __('gshome.portals.my.checked_at', ['time' => $card['checkedAt']]) }}
                            @endif
                        @endif
                    </span>
                </x-slot>

                <form wire:submit="save('{{ $key }}')" class="grid gap-4">
                    <div>
                        <label
                            class="mb-1 block text-sm font-medium"
                            for="login-{{ $key }}"
                            >{{ __('gshome.portals.my.login') }}</label
                        >
                        <x-filament::input.wrapper :valid="! $errors->has('logins.'.$key)">
                            <x-filament::input
                                id="login-{{ $key }}"
                                type="text"
                                autocomplete="off"
                                wire:model="logins.{{ $key }}"
                            />
                        </x-filament::input.wrapper>
                        @error ('logins.'.$key)
                            <p class="text-danger-600 mt-1 text-sm">{{ $message }}</p>
                        @enderror
                    </div>

                    <div>
                        <label
                            class="mb-1 block text-sm font-medium"
                            for="password-{{ $key }}"
                            >{{ __('gshome.portals.my.password') }}</label
                        >
                        <x-filament::input.wrapper :valid="! $errors->has('passwords.'.$key)">
                            <x-filament::input
                                id="password-{{ $key }}"
                                type="password"
                                autocomplete="new-password"
                                :placeholder="$card['account'] ? __('gshome.portals.my.password_placeholder_set') : ''"
                                wire:model="passwords.{{ $key }}"
                            />
                        </x-filament::input.wrapper>
                        @error ('passwords.'.$key)
                            <p class="text-danger-600 mt-1 text-sm">{{ $message }}</p>
                        @enderror
                    </div>

                    @if ($card['hint'])
                        <p class="text-sm" role="status">{{ $card['hint'] }}</p>
                    @endif

                    <div class="flex flex-wrap gap-2">
                        <x-filament::button
                            type="submit"
                            >{{ __('gshome.portals.my.save') }}</x-filament::button
                        >
                        @if ($card['account'])
                            <x-filament::button
                                color="gray"
                                wire:click="recheck('{{ $key }}')"
                                >{{ __('gshome.portals.my.recheck') }}</x-filament::button
                            >
                            <x-filament::button
                                color="danger"
                                outlined
                                wire:click="clear('{{ $key }}')"
                                wire:confirm="{{ __('gshome.portals.my.clear_confirm', ['portal' => $card['name']]) }}"
                                >{{ __('gshome.portals.my.clear') }}</x-filament::button
                            >
                        @endif
                    </div>
                </form>
            </x-filament::section>
        @endforeach
    </div>
</x-filament-panels::page>
