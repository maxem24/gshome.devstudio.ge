{{-- Плитка объявления в сетке «Объектов» и результата поиска: фото — квадрат, чтобы квартиру было видно; дальше заголовок, цена, даты и параметры. --}}
@php ($record = $getRecord())
<div class="flex w-full flex-col gap-3">
    <div
        class="relative aspect-square w-full overflow-hidden rounded-lg bg-gray-100 dark:bg-white/5"
    >
        @if ($record['image'])
            <img
                src="{{ $record['image'] }}"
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
        {{-- На фото метки читаются только на плотной подложке. --}}
        <div class="absolute start-2 top-2 flex flex-wrap gap-1 text-xs font-medium">
            @if ($record['direction'])
                <span
                    class="rounded-md bg-white/90 px-2 py-0.5 text-gray-950 shadow-sm dark:bg-gray-950/80 dark:text-white"
                    >{{ $record['direction'] }}</span
                >
            @endif
            @if ($record['partial'] ?? false)
                <span
                    class="rounded-md bg-amber-400/95 px-2 py-0.5 text-amber-950 shadow-sm"
                    >{{ __('gshome.search.card_partial') }}</span
                >
            @endif
        </div>
    </div>

    @if ($record['title'])
        <p
            class="line-clamp-2 text-sm text-gray-600 dark:text-gray-300"
            title="{{ $record['title'] }}"
        >{{ $record['title'] }}</p>
    @endif

    <div class="flex items-baseline justify-between gap-2">
        <span
            class="text-xl font-bold tracking-tight text-gray-950 dark:text-white"
            >{{ $record['price'] }}</span
        >
        <span class="shrink-0 text-xs text-gray-500 dark:text-gray-400">
            {{ $record['source'] }}
        </span>
    </div>
    {{-- Главная дата — по ней «Сначала новые»: агент смотрит сначала на неё. --}}
    @if ($record['listed'] ?? null)
        <div class="-mb-2 text-sm font-semibold text-gray-950 dark:text-white">
            {{ $record['listed'] }}
        </div>
    @endif
    @if ($record['dates'] !== [])
        <div class="text-xs text-gray-500 dark:text-gray-400">
            @foreach ($record['dates'] as $line)
                <div>{{ $line }}</div>
            @endforeach
        </div>
    @endif

    @if ($record['facts'])
        <p class="text-sm font-medium text-gray-950 dark:text-white">{{ $record['facts'] }}</p>
    @endif

    @if ($record['district'] || $record['address'])
        <p class="line-clamp-1 text-sm text-gray-500 dark:text-gray-400">
            {{ collect([$record['district'], $record['address']])->filter()->implode(' · ') }}
        </p>
    @endif

    @if ($record['ownership_notes'])
        <div class="text-sm text-gray-600 dark:text-gray-300">
            {{-- Строки уже экранированы в ListingRows::notes(); чистим ещё раз, как делал TextColumn::html(). --}}
            {{ str($record['ownership_notes'])->sanitizeHtml()->toHtmlString() }}
        </div>
    @endif

    {{-- Метки — последняя строка: справа от неё на «Объектах» встаёт «Сохранить» (gs-listing-cards в theme.css). --}}
    <div class="gs-card-badges mt-auto flex flex-wrap items-center gap-2">
        @if ($record['ours_url'] ?? null)
            <a href="{{ $record['ours_url'] }}"
                ><x-filament::badge
                    color="success"
                    size="sm"
                    icon="heroicon-m-check-badge"
                    >{{ __('gshome.portals.ours_badge') }}</x-filament::badge
                ></a
            >
        @endif
        <x-filament::badge
            :color="$record['poster_color']"
            size="sm"
            >{{ $record['category'] }}</x-filament::badge
        >
        @if ($record['show_ownership'])
            <x-filament::badge
                :color="$record['ownership_color']"
                size="sm"
                >{{ $record['ownership_label'] }}</x-filament::badge
            >
        @endif
    </div>
</div>
