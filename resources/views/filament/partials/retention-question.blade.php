<div class="space-y-3" data-retention-question>
    <p class="text-sm">{{ $text }}</p>
    @if ($check->status !== \App\Models\RetentionCheck::WAITING)
        <p class="text-sm font-medium">{{ __('retention.status.'.$check->status) }}</p>
    @endif
    <div class="flex flex-wrap gap-2">
        @foreach ($answers as $answer => $label)
            <x-filament::button
                size="sm"
                :color="in_array($answer, ['snooze', 'gone'], true) ? 'gray' : 'primary'"
                wire:click="answer('{{ $answer }}')"
                wire:loading.attr="disabled"
            >
                {{ __($label) }}
            </x-filament::button>
        @endforeach
    </div>
</div>
