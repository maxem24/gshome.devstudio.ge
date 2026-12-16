{{-- Валюта цен сотрудника: $ или ₾ (решение 17.12.2026). Сервер пишет выбор и возвращает на ту же страницу. --}}
@php ($current = auth()->user()?->price_currency ?? 'USD')
<form
    method="POST"
    action="{{ route('price.currency') }}"
    class="inline-flex overflow-hidden rounded-lg text-sm font-semibold ring-1 ring-gray-950/10 dark:ring-white/20"
    data-price-currency="{{ $current }}"
>
    @csrf
    @foreach (['USD' => '$', 'GEL' => '₾'] as $code => $sign)
        <button
            type="submit"
            name="currency"
            value="{{ $code }}"
            title="{{ __($code === 'GEL' ? 'gshome.price.show_gel' : 'gshome.price.show_usd') }}"
            @class ([
                'px-3 py-1',
                'bg-primary-600 text-white' => $current === $code,
                'text-gray-600 hover:bg-gray-50 dark:text-gray-300 dark:hover:bg-white/5' => $current !== $code,
            ])
            @if ($current === $code) aria-pressed="true" disabled @endif
        >
            {{ $sign }}
        </button>
    @endforeach
</form>
