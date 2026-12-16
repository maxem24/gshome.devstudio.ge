{{-- История правок участия в реестре: кто, когда, поле — было → стало. --}}
<div class="space-y-4 text-sm">
    <p class="text-gray-500 dark:text-gray-400">
        {{ __('gshome.register.listing_address_hint', ['address' => $original['address'] ?? '—']) }}
    </p>
    @forelse ($entries as $entry)
        <div class="rounded-lg border border-gray-200 p-3 dark:border-white/10">
            <div class="font-medium">{{ $entry['at'] }} · {{ $entry['by'] ?? '—' }}</div>
            @if ($entry['changes'] === [])
                <div class="text-gray-500 dark:text-gray-400">
                    {{ __('gshome.register.history_no_details') }}
                </div>
            @endif
            @foreach ($entry['changes'] as $field => [$before, $after])
                <div>
                    {{ __('gshome.register.fields.'.$field) }}:
                    <span
                        class="text-gray-500 line-through dark:text-gray-400"
                        >{{ $before ?? '—' }}</span
                    >
                    → {{ $after ?? '—' }}
                </div>
            @endforeach
        </div>
    @empty
        <p class="text-gray-500 dark:text-gray-400">{{ __('gshome.register.history_empty') }}</p>
    @endforelse
</div>
