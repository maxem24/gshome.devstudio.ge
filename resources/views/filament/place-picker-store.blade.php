{{--
    Окно выбора места как на MyHome (решение 17.12.2026): одно на панель, открывается из любого экрана
    `$store.placePicker.open(value, done, opts)`. value — {city, districts, subdistricts} (id);
    done получает {city, districts (целые и родители микрорайонов), subdistricts, wholeSubs (район ⇒ его микрорайоны)}.
--}}
<script>
    document.addEventListener('alpine:init', () => {
        const get = async (url) => {
            const r = await fetch(url, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            });
            return r.ok ? r.json() : null;
        };
        const citiesUrl = @js (route('places.cities'));
        const districtsUrl = @js (route('places.districts', ['city' => '__CITY__']));

        Alpine.store('placePicker', {
            shown: false,
            loading: false,
            lockCity: false,
            cities: [],
            defaultCity: null,
            trees: {},
            tree: [],
            city: null,
            whole: [],
            subs: [],
            term: '',
            done: null,

            async open(value, done, opts = {}) {
                this.done = done;
                this.lockCity = !!opts.lockCity;
                this.term = '';
                this.shown = true;
                if (!this.cities.length) {
                    const answer = await get(citiesUrl);
                    this.cities = answer?.cities ?? [];
                    this.defaultCity = answer?.default ?? null;
                }
                this.city = Number(value?.city) || this.defaultCity || this.cities[0]?.[0] || null;
                await this.load();
                const subs = (value?.subdistricts ?? []).map(Number);
                this.subs = subs;
                this.whole = (value?.districts ?? [])
                    .map(Number)
                    .filter((d) => !(this.district(d)?.subs ?? []).some((s) => subs.includes(s[0])));
            },
            async load() {
                if (this.city === null) {
                    this.tree = [];
                    return;
                }
                if (!this.trees[this.city]) {
                    this.loading = true;
                    this.trees[this.city] =
                        (await get(districtsUrl.replace('__CITY__', this.city))) ?? [];
                    this.loading = false;
                }
                this.tree = this.trees[this.city];
            },
            async setCity(id) {
                if (this.lockCity || id === this.city) return;
                this.city = id;
                this.whole = [];
                this.subs = [];
                await this.load();
            },
            district(id) {
                return this.tree.find((d) => d.id === id);
            },
            subIds(d) {
                return d.subs.map((s) => s[0]);
            },
            isWhole(d) {
                return this.whole.includes(d.id);
            },
            isSub(d, s) {
                return this.isWhole(d) || this.subs.includes(s[0]);
            },
            partial(d) {
                return !this.isWhole(d) && d.subs.some((s) => this.subs.includes(s[0]));
            },
            toggleDistrict(d) {
                const ids = this.subIds(d);
                this.subs = this.subs.filter((s) => !ids.includes(s));
                this.whole = this.isWhole(d)
                    ? this.whole.filter((w) => w !== d.id)
                    : [...this.whole, d.id];
            },
            toggleSub(d, s) {
                const ids = this.subIds(d);
                if (this.isWhole(d)) {
                    this.whole = this.whole.filter((w) => w !== d.id);
                    this.subs = [...this.subs, ...ids.filter((i) => i !== s[0])];
                    return;
                }
                this.subs = this.subs.includes(s[0])
                    ? this.subs.filter((i) => i !== s[0])
                    : [...this.subs, s[0]];
                // Все микрорайоны района отмечены — это весь район.
                if (ids.length && ids.every((i) => this.subs.includes(i))) this.toggleDistrict(d);
            },
            groups() {
                const t = this.term.trim().toLowerCase();
                if (!t) return this.tree;
                return this.tree
                    .map((d) =>
                        d.label.toLowerCase().includes(t)
                            ? d
                            : { ...d, subs: d.subs.filter((s) => s[1].toLowerCase().includes(t)) }
                    )
                    .filter((d) => d.label.toLowerCase().includes(t) || d.subs.length);
            },
            count() {
                return this.whole.length + this.subs.length;
            },
            clear() {
                this.whole = [];
                this.subs = [];
            },
            apply() {
                const parents = this.tree
                    .filter((d) => d.subs.some((s) => this.subs.includes(s[0])))
                    .map((d) => d.id);
                const wholeSubs = Object.fromEntries(
                    this.whole.map((id) => [id, this.subIds(this.district(id) ?? { subs: [] })])
                );
                this.done?.({
                    city: this.city,
                    districts: [...new Set([...this.whole, ...parents])],
                    subdistricts: [...this.subs],
                    wholeSubs,
                });
                this.shown = false;
            },
        });
    });
</script>
