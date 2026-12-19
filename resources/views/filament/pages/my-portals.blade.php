<x-filament-panels::page>
    @php ($binding = $this->binding)
    <div
        @if ($this->anyChecking() || ($code && ! ($binding?->bound ?? false))) wire:poll.5s @endif
        class="grid gap-6 lg:grid-cols-2"
    >
        <p class="text-sm text-gray-500 lg:col-span-2">{{ __('gshome.portals.my.intro') }}</p>

        <x-filament::section class="lg:col-span-2" wire:key="collector">
            <x-slot name="heading">
                {{ __('gshome.portals.collector.title') }}
            </x-slot>
            <x-slot name="afterHeader">
                <span class="text-sm">
                    @if ($binding === null)
                        {{ __('gshome.portals.collector.site_unavailable') }}
                    @elseif (! $binding->bound)
                        {{ __('gshome.portals.collector.not_bound') }}
                    @else
                        {{ $binding->name }} ·
                        {{ $binding->online ? __('gshome.portals.collector.online') : __('gshome.portals.collector.offline') }}
                        @if ($binding->version)
                            · {{ $binding->version }}
                        @endif
                    @endif
                </span>
            </x-slot>

            <div class="grid gap-3 text-sm">
                <p class="text-gray-500">{{ __('gshome.portals.collector.intro') }}</p>

                @if ($binding?->bound && ! $binding->portalsReady)
                    <p class="text-warning-600 dark:text-warning-400" role="status">
                        {{ __('gshome.portals.collector.update') }}
                    </p>
                @endif

                @if ($binding !== null && ! $binding->bound)
                    @if ($code)
                        <p class="font-mono text-3xl font-semibold tracking-widest">{{ $code }}</p>
                        <p>{{ __('gshome.portals.collector.code_until', ['time' => $codeUntil]) }}</p>
                        <p class="text-gray-500">{{ __('gshome.portals.collector.code_hint') }}</p>
                    @endif
                    <div>
                        <x-filament::button
                            wire:click="issueCode"
                            >{{ __('gshome.portals.collector.get_code') }}</x-filament::button
                        >
                    </div>
                @elseif ($binding?->bound)
                    <div>
                        <x-filament::button
                            color="danger"
                            outlined
                            wire:click="unbind"
                            wire:confirm="{{ __('gshome.portals.collector.unbind_confirm') }}"
                            >{{ __('gshome.portals.collector.unbind') }}</x-filament::button
                        >
                    </div>
                @endif
            </div>
        </x-filament::section>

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
