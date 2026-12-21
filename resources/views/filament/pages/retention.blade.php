<x-filament-panels::page>
    @if ($this->seesReport())
        <x-filament::tabs>
            <x-filament::tabs.item
                :active="$tab !== 'report'"
                wire:click="$set('tab', 'questions')"
            >
                {{ __('retention.tabs.questions') }}
            </x-filament::tabs.item>
            <x-filament::tabs.item :active="$tab === 'report'" wire:click="$set('tab', 'report')">
                {{ __('retention.report.title') }}
            </x-filament::tabs.item>
        </x-filament::tabs>
    @endif

    @if ($report = $this->report())
        <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('retention.report.mode.'.$report['mode']) }}</p>
        <p class="font-medium">{{ __('retention.report.asked', ['count' => $report['asked']]) }}</p>
        @foreach ($report['groups'] as $group => $rows)
            <x-filament::section :collapsible="true" :collapsed="$rows === []">
                <x-slot name="heading">
                    {{ __('retention.report.groups.'.$group) }} · {{ count($rows) }}
                </x-slot>
                <x-slot name="description">
                    {{ __('retention.report.hints.'.$group) }}
                </x-slot>
                @if ($rows !== [])
                    <ul class="divide-y divide-gray-200 text-sm dark:divide-white/10">
                        @foreach ($rows as $row)
                            <li class="py-3">
                                <a
                                    href="{{ $row['url'] }}"
                                    class="text-primary-600 dark:text-primary-400 font-medium hover:underline"
                                    >{{ __('retention.report.'.$row['type'], ['id' => $row['listing_id'] ?? $row['id']]).($row['title'] ? ': '.$row['title'] : '') }}</a
                                >
                                <p class="text-gray-500 dark:text-gray-400">
                                    {{ __('retention.report.due', ['date' => $row['due']]) }} · {{ $row['people'] }}
                                    @if ($row['protections'] !== [])
                                        · {{ implode(', ', array_map(fn ($p) => __('retention.protections.'.$p), $row['protections'])) }}
                                    @endif
                                    @if ($row['status'])
                                        · {{ __('retention.status.'.$row['status']) }}
                                    @endif
                                </p>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </x-filament::section>
        @endforeach
        <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('retention.report.closed', $report['closed']) }}</p>
    @else
        @forelse ($this->questions() as $row)
            <x-filament::section wire:key="retention-{{ $row['id'] }}">
                <x-slot name="heading">
                    <a href="{{ $row['url'] }}" class="hover:underline">{{ $row['title'] }}</a>
                </x-slot>
                <x-slot name="description">
                    {{ $row['people'] }}
                </x-slot>
                <livewire:retention-answer
                    :type="$row['type']"
                    :record="$row['record']"
                    :key="'answer-'.$row['id']"
                />
            </x-filament::section>
        @empty
            <x-filament::section>
                <p class="text-sm">{{ __('retention.empty') }}</p>
            </x-filament::section>
        @endforelse
    @endif
</x-filament-panels::page>
