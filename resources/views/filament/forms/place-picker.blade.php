<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    @php ($labels = $getChosenLabels())
    <button
        type="button"
        data-client-place-picker
        x-data
        x-on:click="
            const keys = $wire.$get(@js($getStatePath())) ?? []
            $store.placePicker.open(
                {
                    city: null,
                    districts: keys.filter((k) => k.startsWith('d:')).map((k) => +k.slice(2)),
                    subdistricts: keys.filter((k) => k.startsWith('s:')).map((k) => +k.slice(2)),
                },
                (sel) => {
                    const out = sel.subdistricts.map((s) => 's:' + s)
                    for (const d of sel.districts) {
                        const subs = sel.wholeSubs[d]
                        if (subs === undefined) continue
                        out.push(...(subs.length ? subs.map((s) => 's:' + s) : ['d:' + d]))
                    }
                    $wire.$set(@js($getStatePath()), [...new Set(out)])
                },
                { lockCity: true },
            )
        "
        class="flex w-full items-center gap-2 rounded-lg bg-white px-3 py-2 text-start text-sm shadow-sm ring-1 ring-gray-950/10 dark:bg-white/5 dark:ring-white/20"
    >
        <x-filament::icon icon="heroicon-o-map-pin" class="size-5 shrink-0 text-gray-400" />
        <span @class (['min-w-0 flex-1', 'text-gray-500' => $labels === []])>
            {{ $labels === [] ? __('gshome.place_picker.choose') : implode(', ', $labels) }}
        </span>
    </button>
</x-dynamic-component>
