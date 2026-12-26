{{-- Кнопка «скопировать»: значение — в буфер, иконка на полторы секунды меняется на галочку. --}}
@props (['value', 'label' => null, 'copied' => null, 'icon' => 'heroicon-m-clipboard-document'])

<button
    type="button"
    {{ $attributes->class('rounded p-1 text-gray-500 hover:bg-gray-100 hover:text-gray-800 dark:text-gray-400 dark:hover:bg-white/10 dark:hover:text-gray-100') }}
    x-data="{ copied: false }"
    x-on:click.prevent.stop="
        window.navigator.clipboard.writeText(@js((string) $value));
        copied = true;
        setTimeout(() => (copied = false), 1500);
    "
    :title="copied ? @js($copied ?? __('gshome.listings.copied')) : @js($label ?? __('gshome.listings.copy'))"
    :aria-label="copied ? @js($copied ?? __('gshome.listings.copied')) : @js($label ?? __('gshome.listings.copy'))"
>
    <x-filament::icon :icon="$icon" class="h-4 w-4" x-show="!copied" />
    <x-filament::icon
        icon="heroicon-m-check"
        class="text-success-600 dark:text-success-400 h-4 w-4"
        x-cloak
        x-show="copied"
    />
</button>
