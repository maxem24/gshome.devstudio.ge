{{-- Фильтр места на «Объектах»: кнопка открывает окно как на MyHome (решение 17.12.2026). --}}
<div class="space-y-1">
    <span
        class="text-sm font-medium text-gray-950 dark:text-white"
        >{{ __('gshome.listings.city') }}</span
    >
    <button
        type="button"
        data-place-filter
        x-data
        x-on:click="
            const l = $wire.tableDeferredFilters?.location ?? {};
            $store.placePicker.open(
                {
                    city: l.city_id,
                    districts: l.district_ids ?? (l.district_id ? [l.district_id] : []),
                    subdistricts: l.subdistrict_ids ?? [],
                },
                (sel) => $wire.applyPlace(sel.city, sel.districts, sel.subdistricts)
            );
        "
        class="flex w-full items-center gap-2 rounded-lg bg-white px-3 py-2 text-start text-sm shadow-sm ring-1 ring-gray-950/10 dark:bg-white/5 dark:ring-white/20"
    >
        <x-filament::icon icon="heroicon-o-map-pin" class="size-5 shrink-0 text-gray-400" />
        <span
            @class (['min-w-0 flex-1 truncate', 'text-gray-500' => $label === null || $label === ''])
        >
            {{ filled($label) ? $label : __('gshome.place_picker.any') }}
        </span>
    </button>
</div>
