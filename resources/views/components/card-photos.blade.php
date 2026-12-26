{{-- Фото плитки с листанием. Плитка — ссылка, поэтому стрелки гасят переход; фото грузится, когда до него долистали. --}}
@props (['images'])

<div
    {{ $attributes->class('relative w-full overflow-hidden rounded-lg bg-gray-100 dark:bg-white/5') }}
    @if (count($images) > 1)
        data-card-slider
        x-data="{ i: 0, images: @js($images) }"
    @endif
>
    @if ($images !== [])
        <img
            src="{{ $images[0] }}"
            @if (count($images) > 1) x-bind:src="images[i]" @endif
            alt=""
            loading="lazy"
            class="h-full w-full object-cover"
        />
    @else
        <div
            class="flex h-full w-full items-center justify-center text-gray-400 dark:text-gray-600"
        >
            <x-filament::icon icon="heroicon-o-photo" class="h-12 w-12" />
        </div>
    @endif
    @if (count($images) > 1)
        @foreach (['prev' => ['start-2', 'heroicon-o-chevron-left', count($images) - 1], 'next' => ['end-2', 'heroicon-o-chevron-right', 1]] as $key => [$side, $icon, $step])
            <button
                type="button"
                x-on:click.prevent.stop="i = (i + {{ $step }}) % images.length"
                class="{{ $side }} focus-visible:outline-primary-600 absolute top-1/2 flex size-9 -translate-y-1/2 items-center justify-center rounded-full bg-white/90 text-gray-950 shadow-sm focus-visible:outline-2 dark:bg-gray-950/80 dark:text-white"
                aria-label="{{ __('gshome.listings.photo_'.$key) }}"
            >
                <x-filament::icon :icon="$icon" class="size-4" />
            </button>
        @endforeach
        <span
            class="absolute end-2 bottom-2 rounded-full bg-gray-950/70 px-2 py-0.5 text-xs font-medium text-white"
            x-text="i + 1 + ' / ' + images.length"
            >1 / {{ count($images) }}</span
        >
    @endif
    {{ $slot }}
</div>
