{{-- Фото карточки объекта: листание, миниатюры, просмотр на весь экран. --}}
<div
    data-listing-carousel
    x-data="{
                        i: 0,
                        n: {{ count($images) }},
                        startX: null,
                        open: false,
                        urls: @js(array_column($images, 'url')),
                        show() {
                            this.open = true
                        },
                        hide() {
                            this.open = false
                            this.$root.focus()
                        },
                        prev() { this.i = (this.i - 1 + this.n) % this.n },
                        next() { this.i = (this.i + 1) % this.n },
                    }"
    role="region"
    aria-roledescription="carousel"
    aria-label="{{ __('gshome.listings.photos') }}"
    tabindex="0"
    x-effect="document.body.style.overflow = open ? 'hidden' : ''"
    x-on:keydown.arrow-left.prevent="open || prev()"
    x-on:keydown.arrow-right.prevent="open || next()"
    x-on:touchstart.passive="startX = $event.changedTouches[0].clientX"
    x-on:touchend.passive="
        if (startX === null) return;
        const dx = $event.changedTouches[0].clientX - startX;
        if (dx > 40) prev();
        if (dx < -40) next();
        startX = null;
    "
    class="lg:col-start-1 lg:row-span-2 lg:row-start-1"
>
    <div
        class="relative overflow-hidden rounded-xl bg-gray-100 ring-1 ring-gray-950/5 dark:bg-white/5 dark:ring-white/10"
    >
        @foreach ($images as $index => $image)
            <button
                type="button"
                x-on:click="show()"
                x-show="i === {{ $index }}"
                @if ($index !== 0) x-cloak @endif
                aria-label="{{ __('gshome.listings.photo_open') }}"
                class="relative block aspect-[4/3] w-full cursor-zoom-in overflow-hidden lg:aspect-auto lg:h-[min(32rem,calc(100vh-10rem))]"
            >
                {{-- Снимок виден целиком; поля вокруг него закрывает он же, размытый. --}}
                <img
                    src="{{ $image['url_thumb'] ?? $image['url'] }}"
                    alt=""
                    aria-hidden="true"
                    class="absolute inset-0 h-full w-full scale-110 object-cover opacity-70 blur-2xl"
                    loading="lazy"
                />
                <img
                    src="{{ $image['url'] }}"
                    alt=""
                    class="relative h-full w-full object-contain"
                    @if ($index === 0) loading="eager" @else loading="lazy" @endif
                />
            </button>
        @endforeach
        @if (count($images) > 1)
            <button
                type="button"
                x-on:click="prev()"
                class="focus-visible:outline-primary-600 absolute start-2 top-1/2 flex size-11 -translate-y-1/2 items-center justify-center rounded-full bg-white/90 text-gray-950 shadow-sm focus-visible:outline-2 dark:bg-gray-950/80 dark:text-white"
            >
                <span class="sr-only">{{ __('gshome.listings.photos') }}</span>
                <x-filament::icon icon="heroicon-o-chevron-left" class="size-5" />
            </button>
            <button
                type="button"
                x-on:click="next()"
                class="focus-visible:outline-primary-600 absolute end-2 top-1/2 flex size-11 -translate-y-1/2 items-center justify-center rounded-full bg-white/90 text-gray-950 shadow-sm focus-visible:outline-2 dark:bg-gray-950/80 dark:text-white"
            >
                <span class="sr-only">{{ __('gshome.listings.photos') }}</span>
                <x-filament::icon icon="heroicon-o-chevron-right" class="size-5" />
            </button>
            <p
                class="absolute end-2 bottom-2 rounded-full bg-gray-950/70 px-3 py-1 text-sm font-medium text-white"
                x-text="@js(__('gshome.listings.photo_position')).replace(':current', i + 1).replace(':total', n)"
            >
                {{ __('gshome.listings.photo_position', ['current' => 1, 'total' => count($images)]) }}
            </p>
        @endif
    </div>
    @if (count($images) > 1)
        <div class="mt-2 hidden gap-2 overflow-x-auto lg:flex">
            @foreach ($images as $index => $image)
                <button
                    type="button"
                    x-on:click="i = {{ $index }}"
                    x-bind:class="i === {{ $index }} ? 'ring-primary-600 dark:ring-primary-400' : 'ring-transparent'"
                    class="h-16 w-20 shrink-0 overflow-hidden rounded-lg ring-2"
                >
                    <img
                        src="{{ $image['url_thumb'] ?? $image['url'] }}"
                        alt=""
                        class="h-full w-full object-cover"
                    />
                </button>
            @endforeach
        </div>
    @endif
    {{-- Просмотр поверх страницы, а не в новом окне: в программе JS Home Pro ссылка открывала другой браузер. --}}
    <template x-teleport="body">
        <div
            data-photo-viewer
            x-show="open"
            x-cloak
            x-on:click="hide()"
            x-on:keydown.escape.window="open && hide()"
            x-on:keydown.arrow-left.window="open && prev()"
            x-on:keydown.arrow-right.window="open && next()"
            x-on:touchstart.passive="startX = $event.changedTouches[0].clientX"
            x-on:touchend.passive="
                if (startX === null) return;
                const dx = $event.changedTouches[0].clientX - startX;
                if (dx > 40) prev();
                if (dx < -40) next();
                startX = null;
            "
            role="dialog"
            aria-modal="true"
            aria-label="{{ __('gshome.listings.photos') }}"
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/90 p-4"
        >
            <img
                x-bind:src="open ? urls[i] : ''"
                x-on:click.stop
                alt=""
                class="max-h-full max-w-full object-contain"
            />
            <button
                type="button"
                x-effect="open && setTimeout(() => $el.focus(), 50)"
                x-on:click.stop="hide()"
                class="absolute end-4 top-4 flex size-12 items-center justify-center rounded-full bg-white/90 text-gray-950 shadow-sm focus-visible:outline-2 focus-visible:outline-white"
                aria-label="{{ __('gshome.listings.photo_close') }}"
            >
                <x-filament::icon icon="heroicon-o-x-mark" class="size-6" />
            </button>
            @if (count($images) > 1)
                <button
                    type="button"
                    x-on:click.stop="prev()"
                    class="absolute start-4 top-1/2 flex size-12 -translate-y-1/2 items-center justify-center rounded-full bg-white/90 text-gray-950 shadow-sm focus-visible:outline-2 focus-visible:outline-white"
                    aria-label="{{ __('gshome.listings.photo_prev') }}"
                >
                    <x-filament::icon icon="heroicon-o-chevron-left" class="size-6" />
                </button>
                <button
                    type="button"
                    x-on:click.stop="next()"
                    class="absolute end-4 top-1/2 flex size-12 -translate-y-1/2 items-center justify-center rounded-full bg-white/90 text-gray-950 shadow-sm focus-visible:outline-2 focus-visible:outline-white"
                    aria-label="{{ __('gshome.listings.photo_next') }}"
                >
                    <x-filament::icon icon="heroicon-o-chevron-right" class="size-6" />
                </button>
                <p
                    class="absolute bottom-4 left-1/2 -translate-x-1/2 rounded-full bg-gray-950/70 px-3 py-1 text-sm font-medium text-white"
                    x-text="i + 1 + ' / ' + n"
                ></p>
            @endif
        </div>
    </template>
</div>
