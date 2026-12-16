{{-- Окно выбора места (решение 17.12.2026); состояние и логика — в $store.placePicker (place-picker-store). --}}
<div
    x-data
    x-show="$store.placePicker.shown"
    x-cloak
    x-on:keydown.escape.window="$store.placePicker.shown = false"
    class="fixed inset-0 z-50 flex items-center justify-center bg-gray-950/50 p-2 sm:p-6"
    data-place-picker
>
    <div
        x-on:click.outside="$store.placePicker.shown = false"
        class="flex max-h-[85vh] w-full max-w-4xl flex-col overflow-hidden rounded-xl bg-white shadow-xl dark:bg-gray-900"
    >
        <div
            class="flex flex-wrap items-center gap-3 border-b border-gray-200 px-4 py-3 sm:flex-nowrap sm:px-5 dark:border-white/10"
        >
            <h2 class="flex-1 text-lg font-semibold">{{ __('gshome.place_picker.title') }}</h2>
            <x-filament::input.wrapper
                prefix-icon="heroicon-m-magnifying-glass"
                class="order-last w-full sm:order-none sm:w-72"
            >
                <x-filament::input
                    type="search"
                    x-model="$store.placePicker.term"
                    placeholder="{{ __('gshome.place_picker.search') }}"
                />
            </x-filament::input.wrapper>
            <button
                type="button"
                x-on:click="$store.placePicker.shown = false"
                class="rounded-lg p-2 text-gray-500 hover:bg-gray-100 dark:hover:bg-white/5"
                aria-label="{{ __('gshome.place_picker.close') }}"
            >
                ✕
            </button>
        </div>

        <div class="flex min-h-0 flex-1 flex-col sm:flex-row">
            <ul
                x-show="!$store.placePicker.lockCity"
                class="flex shrink-0 gap-1 overflow-x-auto border-b border-gray-200 p-2 sm:block sm:w-48 sm:overflow-y-auto sm:border-e sm:border-b-0 dark:border-white/10"
            >
                <template x-for="c in $store.placePicker.cities" :key="c[0]">
                    <li class="shrink-0">
                        <button
                            type="button"
                            x-on:click="$store.placePicker.setCity(c[0])"
                            x-text="c[1]"
                            :class="c[0] === $store.placePicker.city
                                ? 'bg-gray-100 font-semibold dark:bg-white/10'
                                : 'hover:bg-gray-50 dark:hover:bg-white/5'"
                            class="rounded-lg px-3 py-2 text-start text-sm whitespace-nowrap sm:w-full sm:truncate"
                        ></button>
                    </li>
                </template>
            </ul>

            <div class="min-w-0 flex-1 overflow-y-auto p-4">
                <p x-show="$store.placePicker.loading" class="text-sm text-gray-500">
                    {{ __('gshome.place_picker.loading') }}
                </p>
                <p
                    x-show="!$store.placePicker.loading && !$store.placePicker.groups().length"
                    class="text-sm text-gray-500"
                >
                    {{ __('gshome.place_picker.empty') }}
                </p>
                <div class="columns-1 gap-6 sm:columns-2 lg:columns-3">
                    <template x-for="d in $store.placePicker.groups()" :key="d.id">
                        <div class="mb-4 break-inside-avoid">
                            <label
                                class="flex cursor-pointer items-center gap-2 py-1 text-sm font-semibold"
                            >
                                <input
                                    type="checkbox"
                                    class="text-primary-600 rounded border-gray-300 dark:border-white/20 dark:bg-white/5"
                                    :checked="$store.placePicker.isWhole(d)"
                                    :indeterminate="$store.placePicker.partial(d)"
                                    x-on:change="$store.placePicker.toggleDistrict(d)"
                                />
                                <span x-text="d.label"></span>
                            </label>
                            <template x-for="s in d.subs" :key="s[0]">
                                <label
                                    class="flex cursor-pointer items-center gap-2 py-1 ps-1 text-sm"
                                >
                                    <input
                                        type="checkbox"
                                        class="text-primary-600 rounded border-gray-300 dark:border-white/20 dark:bg-white/5"
                                        :checked="$store.placePicker.isSub(d, s)"
                                        x-on:change="$store.placePicker.toggleSub(d, s)"
                                    />
                                    <span x-text="s[1]"></span>
                                </label>
                            </template>
                        </div>
                    </template>
                </div>
            </div>
        </div>

        <div
            class="flex justify-end gap-3 border-t border-gray-200 px-4 py-3 sm:px-5 dark:border-white/10"
        >
            <x-filament::button color="gray" x-on:click="$store.placePicker.clear()">
                {{ __('gshome.place_picker.clear') }}
            </x-filament::button>
            <x-filament::button x-on:click="$store.placePicker.apply()">
                {{ __('gshome.place_picker.apply') }}
                <span
                    x-show="$store.placePicker.count()"
                    x-text="'(' + $store.placePicker.count() + ')'"
                ></span>
            </x-filament::button>
        </div>
    </div>
</div>
