@if ($this->portalsVisible())
    @php ($cards = $this->portalCards())
    {{-- Порталы: пока идёт задание, секция раз в 5 с перечитывает состояние (portalPoll: окно «нет денег») --}}
    <div data-portals-section @if ($this->portalsBusy()) wire:poll.5s="portalPoll" @endif>
        <x-filament::section>
            <x-slot name="heading">
                {{ __('gshome.portals.card.heading') }}
            </x-slot>
            @if ($this->portalCanPublishBoth($cards))
                <x-slot name="afterHeader">
                    <x-filament::button
                        size="sm"
                        wire:click="mountAction('portalPublishBoth')"
                        >{{ __('gshome.portals.card.button.publish_both') }}</x-filament::button
                    >
                </x-slot>
            @endif
            @if ($this->portalListingRemoved())
                <p class="text-danger-600 dark:text-danger-400 mb-4 font-medium">{{ __('gshome.portals.card.listing_removed') }}</p>
            @endif
            <div class="grid gap-4 lg:grid-cols-2">
                @foreach ($cards as $p)
                    @php ($key = $p['key'])
                    <div
                        wire:key="portal-card-{{ $key }}"
                        class="space-y-3 rounded-xl p-4 ring-1 ring-gray-950/5 dark:ring-white/10"
                    >
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <p class="font-semibold text-gray-950 dark:text-white">{{ $p['name'] }}</p>
                            <div class="flex flex-wrap items-center gap-2">
                                @foreach ($p['chips'] as $chip)
                                    @if ($chip['url'])
                                        <a href="{{ $chip['url'] }}" target="_blank" rel="noopener"
                                            ><x-filament::badge :color="$chip['color']"
                                                >{{ $chip['label'] }} ↗</x-filament::badge
                                            ></a
                                        >
                                    @else
                                        <x-filament::badge
                                            :color="$chip['color']"
                                            >{{ $chip['label'] }}</x-filament::badge
                                        >
                                    @endif
                                    @if ($chip['copy'] ?? null)
                                        <x-copy-button
                                            :value="$chip['copy']"
                                            data-copy-portal-number="{{ $chip['copy'] }}"
                                        />
                                    @endif
                                @endforeach
                            </div>
                        </div>

                        @if ($p['steps'] !== [])
                            {{-- Шкала хода публикации: шаги задания, текущий крутится, упавший красный --}}
                            <ol
                                class="flex flex-wrap items-center gap-x-2 gap-y-1 text-sm"
                                data-portal-steps
                            >
                                @foreach ($p['steps'] as $step)
                                    <li
                                        class="flex items-center gap-1"
                                        data-step="{{ $step['key'] }}:{{ $step['state'] }}"
                                    >
                                        @if ($step['state'] === 'done')
                                            <x-filament::icon
                                                icon="heroicon-m-check-circle"
                                                class="text-success-600 dark:text-success-400 h-5 w-5"
                                            />
                                            <span
                                                class="text-gray-700 dark:text-gray-200"
                                                >{{ $step['label'] }}</span
                                            >
                                        @elseif ($step['state'] === 'current')
                                            <x-filament::loading-indicator
                                                class="text-primary-600 dark:text-primary-400 h-5 w-5"
                                            />
                                            <span
                                                class="text-primary-600 dark:text-primary-400 font-medium"
                                                >{{ $step['label'] }}</span
                                            >
                                        @elseif ($step['state'] === 'failed')
                                            <x-filament::icon
                                                icon="heroicon-m-x-circle"
                                                class="text-danger-600 dark:text-danger-400 h-5 w-5"
                                            />
                                            <span
                                                class="text-danger-600 dark:text-danger-400 font-medium"
                                                >{{ $step['label'] }}</span
                                            >
                                        @else
                                            <span
                                                class="h-5 w-5 rounded-full ring-1 ring-gray-300 ring-inset dark:ring-white/20"
                                            ></span>
                                            <span
                                                class="text-gray-400 dark:text-gray-500"
                                                >{{ $step['label'] }}</span
                                            >
                                        @endif
                                    </li>
                                    @if (! $loop->last)
                                        <li
                                            aria-hidden="true"
                                            class="text-gray-300 dark:text-gray-600"
                                        >
                                            →
                                        </li>
                                    @endif
                                @endforeach
                            </ol>
                        @endif

                        @if ($p['error'])
                            <p class="text-danger-600 dark:text-danger-400 text-sm">{{ $p['error'] }}</p>
                        @endif
                        @if (($p['sheet'] ?? null) === 'failed')
                            <p class="text-warning-600 dark:text-warning-400 text-sm" data-sheet-failed>{{ __('gshome.portals.card.sheet_failed') }}</p>
                        @elseif (($p['sheet'] ?? null) === 'written')
                            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('gshome.portals.card.sheet_written') }}</p>
                        @endif
                        @if ($p['synced'])
                            <p class="text-sm text-gray-500 dark:text-gray-400">
                                {{ __('gshome.portals.card.synced', ['time' => $p['synced']]) }}
                            </p>
                        @endif
                        @if ($p['oursChanged'])
                            <p class="text-warning-600 dark:text-warning-400 text-sm font-medium">
                                {{ __('gshome.portals.card.ours_changed') }}
                            </p>
                        @endif

                        @if ($p['connect'])
                            <p class="text-sm">
                                <a
                                    href="{{ $p['link'] }}"
                                    class="text-primary-600 dark:text-primary-400 underline"
                                    >{{ __('gshome.portals.start.no_account', ['portal' => $p['name']]) }}</a
                                >
                            </p>
                        @endif
                        @if ($p['blocked'])
                            <p class="text-warning-600 dark:text-warning-400 text-sm">{{ $p['blocked'] }}</p>
                        @endif

                        @if ($p['diff'])
                            <div
                                class="bg-warning-50 dark:bg-warning-400/10 rounded-lg p-3 text-sm"
                            >
                                <p class="font-medium text-gray-950 dark:text-white">
                                    {{ __('gshome.portals.card.diff_title') }}
                                </p>
                                <ul class="mt-2 space-y-1.5">
                                    @foreach ($p['diff'] as $line)
                                        <li>
                                            <label class="flex items-start gap-2">
                                                @if ($p['acceptable'] && $line['acceptable'])
                                                    <input
                                                        type="checkbox"
                                                        class="mt-1 rounded"
                                                        wire:model="acceptFields.{{ $key }}"
                                                        value="{{ $line['field'] }}"
                                                    />
                                                @endif
                                                <span class="min-w-0 break-words">
                                                    {{ __('gshome.portals.card.diff_line', ['field' => $line['label'], 'ours' => $line['ours'], 'portal' => $line['portal']]) }}
                                                    @unless ($line['acceptable'])
                                                        <span class="text-gray-500"
                                                            >({{ __('gshome.portals.card.photo_only') }})</span
                                                        >
                                                    @endunless
                                                </span>
                                            </label>
                                        </li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif

                        @if ($p['collector'] ?? null)
                            <p class="text-warning-600 dark:text-warning-400 text-sm">
                                {{ $p['collector'] }}
                                <a
                                    href="{{ $p['link'] }}"
                                    class="underline"
                                    >{{ __('gshome.portals.card.collector.link') }}</a
                                >
                            </p>
                        @endif

                        @if ($p['collecting'])
                            <p class="text-info-600 dark:text-info-400 text-sm">
                                {{ __('gshome.portals.card.collecting') }}
                            </p>
                        @endif

                        <div class="flex flex-wrap gap-2">
                            @if ($p['can']['publishNew'])
                                <x-filament::button
                                    size="sm"
                                    wire:click="mountAction('portalPublishNew', { portal: '{{ $key }}' })"
                                    >{{ __('gshome.portals.card.button.publish') }}</x-filament::button
                                >
                            @endif
                            @if ($p['can']['fillAndPublish'] ?? false)
                                <x-filament::button
                                    size="sm"
                                    wire:click="mountAction('portalFillAndPublish', { portal: '{{ $key }}' })"
                                    >{{ __('gshome.portals.card.button.fill_and_publish') }}</x-filament::button
                                >
                            @endif
                            @if ($p['can']['publish'])
                                <x-filament::button
                                    size="sm"
                                    wire:click="mountAction('portalPublish', { portal: '{{ $key }}' })"
                                    >{{ __('gshome.portals.card.button.publish') }}</x-filament::button
                                >
                            @endif
                            @if ($p['can']['saveDraft'])
                                <x-filament::button
                                    size="sm"
                                    :color="'gray'"
                                    wire:click="mountAction('portalSaveDraft', { portal: '{{ $key }}' })"
                                    >{{ __('gshome.portals.card.button.save_draft') }}</x-filament::button
                                >
                            @endif
                            @if ($p['can']['pay'])
                                <x-filament::button
                                    size="sm"
                                    wire:click="mountAction('portalPay', { portal: '{{ $key }}' })"
                                    >{{ __('gshome.portals.card.button.pay') }}</x-filament::button
                                >
                            @endif
                            @if ($p['can']['push'])
                                <x-filament::button
                                    size="sm"
                                    wire:click="mountAction('portalPush', { portal: '{{ $key }}' })"
                                    >{{ __('gshome.portals.card.button.push') }}</x-filament::button
                                >
                            @endif
                            @if ($p['acceptable'])
                                <x-filament::button
                                    size="sm"
                                    color="gray"
                                    wire:click="portalAccept('{{ $key }}')"
                                    >{{ __('gshome.portals.card.button.accept') }}</x-filament::button
                                >
                            @endif
                            @if ($p['can']['sheetRetry'] ?? false)
                                <x-filament::button
                                    size="sm"
                                    color="gray"
                                    wire:click="mountAction('portalSheetRetry', { portal: '{{ $key }}' })"
                                    >{{ __('gshome.portals.card.button.sheet_retry') }}</x-filament::button
                                >
                            @endif
                            @if ($p['can']['pull'])
                                <x-filament::button
                                    size="sm"
                                    color="gray"
                                    wire:click="mountAction('portalPull', { portal: '{{ $key }}' })"
                                    >{{ __('gshome.portals.card.button.pull') }}</x-filament::button
                                >
                            @endif
                            @if ($p['can']['edit'])
                                <x-filament::button
                                    size="sm"
                                    color="gray"
                                    wire:click="mountAction('portalEdit', { portal: '{{ $key }}' })"
                                    >{{ __('gshome.portals.card.button.edit') }}</x-filament::button
                                >
                            @endif
                            @if ($p['can']['dismiss'])
                                <x-filament::button
                                    size="sm"
                                    color="danger"
                                    wire:click="mountAction('portalDismiss', { portal: '{{ $key }}' })"
                                    >{{ __('gshome.portals.card.button.dismiss') }}</x-filament::button
                                >
                            @endif
                            @if ($p['can']['discard'])
                                <x-filament::button
                                    size="sm"
                                    color="danger"
                                    wire:click="mountAction('portalDiscard', { portal: '{{ $key }}' })"
                                    >{{ __('gshome.portals.card.button.discard') }}</x-filament::button
                                >
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>
        </x-filament::section>
    </div>
@endif
