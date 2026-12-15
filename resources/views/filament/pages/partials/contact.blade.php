<div class="space-y-2 text-sm">
    {{-- Номер — текстом с копированием, без звонка по нажатию (запрос клиента 15.12.2026). --}}
    <p class="flex items-center gap-2 text-lg font-semibold">
        <span>{{ $phone }}</span>
        @if ($phone)
            <x-copy-button :value="$phone" />
        @endif
    </p>
    <p class="text-gray-500">{{ __('gshome.listings.contact_hint') }}</p>
</div>
