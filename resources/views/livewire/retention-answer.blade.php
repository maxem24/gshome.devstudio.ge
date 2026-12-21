<div>
    @if ($check)
        <div class="space-y-3" data-retention-question>
            <p class="text-sm">{{ $text }}</p>
            @if ($check->status !== \App\Models\RetentionCheck::WAITING)
                <p class="text-sm font-medium">{{ __('retention.status.'.$check->status) }}</p>
            @endif
            <div class="flex flex-wrap gap-2">
                @if ($editUrl)
                    <x-filament::button tag="a" size="sm" :href="$editUrl">
                        {{ __('retention.set_tag') }}
                    </x-filament::button>
                @endif
                @foreach ($answers as $answer => $label)
                    <x-filament::button
                        size="sm"
                        :color="$answer === 'still' ? 'primary' : 'gray'"
                        wire:click="answer('{{ $answer }}')"
                        wire:loading.attr="disabled"
                    >
                        {{ __($label) }}
                    </x-filament::button>
                @endforeach
            </div>
        </div>
    @endif
</div>
