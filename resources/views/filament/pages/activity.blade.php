<x-filament-panels::page>
    {{-- Обновление раз в 30 секунд: статус «в сети» меняется сам. --}}
    <div wire:poll.30s>{{ $this->table }}</div>

    @if ($view = $this->dayView())
        @php ($day = $this->selectedDay())
        {{-- День общий для обоих блоков: взятое в работу и сессии. --}}
        <div class="flex flex-wrap items-center justify-between gap-4">
            <h2 class="text-xl font-semibold">{{ $view['name'] }} · {{ $view['day'] }}</h2>
            <div class="flex flex-wrap items-center gap-2">
                <x-filament::button
                    size="sm"
                    color="gray"
                    wire:click="shiftDay(-1)"
                    icon="heroicon-m-chevron-left"
                    :disabled="$day->lte(\App\Filament\Pages\ActivityPage::firstDay())"
                >
                    {{ __('gshome.activity.prev_day') }}
                </x-filament::button>
                <x-filament::input.wrapper>
                    <x-filament::input
                        type="date"
                        wire:model.live="day"
                        :min="\App\Filament\Pages\ActivityPage::firstDay()->toDateString()"
                        :max="\App\Filament\Pages\ActivityPage::today()->toDateString()"
                        :aria-label="__('gshome.activity.pick_day')"
                    />
                </x-filament::input.wrapper>
                <x-filament::button
                    size="sm"
                    color="gray"
                    wire:click="shiftDay(1)"
                    icon="heroicon-m-chevron-right"
                    icon-position="after"
                    :disabled="$day->gte(\App\Filament\Pages\ActivityPage::today())"
                >
                    {{ __('gshome.activity.next_day') }}
                </x-filament::button>
            </div>
        </div>

        @livewire (\App\Livewire\AgentDrive::class, ['person' => $this->person, 'day' => $day->toDateString()], key('drive-'.$this->person.'-'.$day->toDateString()))

        <x-filament::section>
            <x-slot name="heading">
                {{ __('gshome.activity.day_heading') }}
            </x-slot>
            <x-slot name="description">
                {{ __('gshome.activity.active_total', ['time' => $view['active']]) }}
            </x-slot>

            @if ($view['sessions'])
                {{-- Вид — как у таблицы «Драйва»: строка-группа на сессию, под ней страницы. --}}
                <div class="-m-6 overflow-x-auto">
                    <table class="w-full text-start text-sm">
                        <thead>
                            <tr class="border-b border-gray-200 dark:border-white/10">
                                <th class="w-32 px-6 py-3.5 text-start font-semibold">
                                    {{ __('gshome.activity.columns.time') }}
                                </th>
                                <th class="px-3 py-3.5 text-start font-semibold">
                                    {{ __('gshome.activity.columns.page') }}
                                </th>
                                <th class="w-40 px-6 py-3.5 text-end font-semibold">
                                    {{ __('gshome.activity.columns.active') }}
                                </th>
                            </tr>
                        </thead>
                        @foreach ($view['sessions'] as $session)
                            <tbody class="divide-y divide-gray-200 dark:divide-white/5">
                                <tr class="bg-gray-50 dark:bg-white/5">
                                    <td colspan="3" class="px-6 py-3 font-medium">
                                        {{ $session['from'] }} – {{ $session['to'] }}
                                        @if ($session['end'])
                                            <span class="text-gray-500 dark:text-gray-400"
                                                >· {{ $session['end'] }}</span
                                            >
                                        @else
                                            <span class="text-success-600"
                                                >· {{ __('gshome.activity.status.online') }}</span
                                            >
                                        @endif
                                    </td>
                                </tr>
                                @foreach ($session['visits'] as $visit)
                                    <tr>
                                        <td class="px-6 py-4 text-gray-500 dark:text-gray-400">
                                            {{ $visit['at'] }}
                                        </td>
                                        <td class="px-3 py-4">{{ $visit['label'] }}</td>
                                        <td
                                            @class (['px-6 py-4 text-end whitespace-nowrap', 'text-gray-400' => $visit['idle']])
                                        >
                                            {{ $visit['active'] }}
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        @endforeach
                    </table>
                </div>
            @else
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('gshome.activity.no_sessions') }}</p>
            @endif
        </x-filament::section>
    @endif
</x-filament-panels::page>
