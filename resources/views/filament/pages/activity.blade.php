<x-filament-panels::page>
    {{-- Обновление раз в 30 секунд: статус «в сети» меняется сам. --}}
    <div wire:poll.30s>{{ $this->table }}</div>

    @if ($view = $this->dayView())
        <x-filament::section>
            <x-slot name="heading">
                {{ $view['name'] }} · {{ $view['day'] }}
            </x-slot>
            <x-slot name="description">
                {{ __('gshome.activity.active_total', ['time' => $view['active']]) }}
            </x-slot>
            <x-slot name="afterHeader">
                <div class="flex gap-2">
                    <x-filament::button
                        size="sm"
                        color="gray"
                        wire:click="shiftDay(-1)"
                        icon="heroicon-m-chevron-left"
                    >
                        {{ __('gshome.activity.prev_day') }}
                    </x-filament::button>
                    <x-filament::button
                        size="sm"
                        color="gray"
                        wire:click="shiftDay(1)"
                        icon="heroicon-m-chevron-right"
                        icon-position="after"
                    >
                        {{ __('gshome.activity.next_day') }}
                    </x-filament::button>
                </div>
            </x-slot>

            @forelse ($view['sessions'] as $session)
                <div class="mb-4">
                    <p class="font-medium">
                        {{ $session['from'] }} – {{ $session['to'] }}
                        @if ($session['end'])
                            <span class="text-sm text-gray-500 dark:text-gray-400"
                                >· {{ $session['end'] }}</span
                            >
                        @else
                            <span class="text-success-600 text-sm"
                                >· {{ __('gshome.activity.status.online') }}</span
                            >
                        @endif
                    </p>
                    <ul class="mt-1 space-y-1 text-sm">
                        @foreach ($session['visits'] as $visit)
                            <li class="flex gap-3">
                                <span
                                    class="w-12 shrink-0 text-gray-500 dark:text-gray-400"
                                    >{{ $visit['at'] }}</span
                                >
                                <a
                                    href="{{ $visit['path'] }}"
                                    target="_blank"
                                    class="flex-1 hover:underline"
                                    >{{ $visit['label'] }}</a
                                >
                                <span
                                    @class (['shrink-0', 'text-gray-400' => $visit['idle']])
                                    >{{ $visit['active'] }}</span
                                >
                            </li>
                        @endforeach
                    </ul>
                </div>
            @empty
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('gshome.activity.no_sessions') }}</p>
            @endforelse
        </x-filament::section>
    @endif
</x-filament-panels::page>
