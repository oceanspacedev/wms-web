@php
    use Filament\Support\Enums\Alignment;
    use Illuminate\Support\Js;

    /** @var \Filament\Tables\Columns\Column $column */
    /** @var \App\Filament\Resources\CsaShipments\Pages\ListCsaShipments $livewire */
    /** @var list<string> $activeValues */
    /** @var list<string> $initialOptions */

    $columnName = $column->getName();
    $columnLabel = $column->getLabel();
    $columnAlignment = $column->getAlignment();
    $columnWidth = $column->getWidth();
    $sortColumn = $livewire->getTableSortColumn();
    $sortDirection = $livewire->getTableSortDirection();
    $isColumnActivelySorted = $sortColumn === $columnName;
    $isColumnSortable = $column->isSortable();
@endphp

<th
    @if ($isColumnSortable)
        aria-sort="{{ $isColumnActivelySorted ? ($sortDirection === 'asc' ? 'ascending' : 'descending') : 'none' }}"
    @endif
    scope="col"
    {{
        $column->getExtraHeaderAttributeBag()
            ->class([
                'fi-ta-header-cell',
                'fi-ta-header-cell-' . str($columnName)->camel()->kebab(),
                'fi-growable' => blank($columnWidth) && $column->canGrow(default: false),
                'fi-grouped' => $column->getGroup(),
                'fi-wrapped' => $column->canHeaderWrap(),
                (($columnAlignment instanceof Alignment) ? "fi-align-{$columnAlignment->value}" : (is_string($columnAlignment) ? $columnAlignment : '')),
                (filled($columnHiddenFrom = $column->getHiddenFrom()) ? "{$columnHiddenFrom}:fi-hidden" : ''),
                (filled($columnVisibleFrom = $column->getVisibleFrom()) ? "{$columnVisibleFrom}:fi-visible" : ''),
            ])
            ->style([
                ('width: ' . e($columnWidth)) => filled($columnWidth),
            ])
    }}
>
    <div
        wire:ignore
        wire:key="dealer-header-filter"
        data-initial-options="{{ json_encode($initialOptions, JSON_UNESCAPED_UNICODE) }}"
        x-data="{
            open: false,
            loading: false,
            search: '',
            options: [],
            initialOptions: [],
            draft: [],
            top: 0,
            left: 0,
            rootEl: null,
            triggerEl: null,
            init() {
                this.rootEl = this.$el;
                this.triggerEl = this.$el.querySelector('[data-dealer-trigger]');
                try {
                    const parsed = JSON.parse(this.$el.dataset.initialOptions || '[]');
                    this.initialOptions = Array.isArray(parsed) ? parsed : [];
                    this.options = [...this.initialOptions];
                } catch (e) {
                    this.initialOptions = [];
                    this.options = [];
                }
                const scroller = this.$el.closest('.fi-ta-content, .overflow-x-auto');
                if (scroller) {
                    scroller.addEventListener('scroll', () => {
                        if (this.open) {
                            this.reposition();
                        }
                    }, { passive: true });
                }
            },
            appliedValues() {
                const raw = $wire.tableFilters?.tujuan_dealer?.values;
                if (Array.isArray(raw)) {
                    return raw.filter((v) => typeof v === 'string' && v.trim() !== '');
                }
                return [];
            },
            appliedCount() {
                return this.appliedValues().length;
            },
            isSortedAsc() {
                return ($wire.tableSort || '') === 'tujuan_dealer:asc';
            },
            isSortedDesc() {
                return ($wire.tableSort || '') === 'tujuan_dealer:desc';
            },
            isActive() {
                return this.appliedCount() > 0 || this.isSortedAsc() || this.isSortedDesc();
            },
            visibleOptions() {
                const list = [...this.options];
                if (this.search.trim() === '') {
                    for (const val of this.draft) {
                        if (! list.includes(val)) {
                            list.unshift(val);
                        }
                    }
                }
                return list;
            },
            reposition() {
                const trigger = this.triggerEl || this.rootEl?.querySelector('[data-dealer-trigger]');
                if (! trigger) {
                    return false;
                }
                const rect = trigger.getBoundingClientRect();
                if (rect.width === 0 && rect.height === 0) {
                    return false;
                }
                const panelWidth = Math.min(280, window.innerWidth - 16);
                const maxLeft = Math.max(8, window.innerWidth - panelWidth - 8);
                this.left = Math.min(Math.max(8, rect.left), maxLeft);
                const estimatedHeight = 350;
                const belowTop = rect.bottom + 6;
                if (belowTop + estimatedHeight > window.innerHeight - 8 && rect.top > estimatedHeight) {
                    this.top = Math.max(8, rect.top - estimatedHeight - 6);
                } else {
                    this.top = Math.max(8, belowTop);
                }
                return true;
            },
            toggle() {
                if (this.open) {
                    this.open = false;
                    return;
                }
                this.draft = [...this.appliedValues()];
                this.search = '';
                this.options = [...this.initialOptions];
                if (! this.reposition()) {
                    return;
                }
                this.open = true;
                this.$nextTick(() => {
                    this.reposition();
                    this.$refs.searchInput?.focus();
                });
            },
            async fetchOptions() {
                const term = this.search.trim();
                if (term === '') {
                    this.options = [...this.initialOptions];
                    return;
                }
                this.loading = true;
                try {
                    const results = await $wire.searchDealerFilterOptions(term);
                    this.options = Array.isArray(results) ? results : [];
                } finally {
                    this.loading = false;
                }
            },
            toggleOption(value) {
                if (this.draft.includes(value)) {
                    this.draft = this.draft.filter((item) => item !== value);
                } else {
                    this.draft = [...this.draft, value];
                }
            },
            selectAllVisible() {
                const next = [...this.draft];
                for (const opt of this.visibleOptions()) {
                    if (! next.includes(opt)) {
                        next.push(opt);
                    }
                }
                this.draft = next;
            },
            clearDraft() {
                this.draft = [];
            },
            async apply() {
                this.open = false;
                await $wire.applyDealerHeaderFilter([...this.draft]);
            },
            async resetFilter() {
                this.draft = [];
                this.open = false;
                await $wire.applyDealerHeaderFilter([]);
            },
        }"
        x-on:keydown.escape.window="open = false"
        x-on:scroll.window.passive="if (open) reposition()"
    >
        <button
            type="button"
            data-dealer-trigger
            x-on:click.stop.prevent="toggle()"
            aria-label="Filter Tujuan / Dealer"
            :aria-expanded="open"
            class="fi-ta-header-cell-sort-btn"
        >
            <span :class="isActive() ? 'text-gray-950 dark:text-white' : ''">{{ $columnLabel }}</span>

            <span
                x-cloak
                x-show="appliedCount() > 0"
                x-text="appliedCount()"
                class="inline-flex h-4 min-w-4 items-center justify-center rounded-full bg-primary-600 px-1 text-[10px] font-semibold leading-none text-white"
            ></span>

            <svg
                xmlns="http://www.w3.org/2000/svg"
                viewBox="0 0 20 20"
                fill="currentColor"
                class="size-4 transition-transform duration-150"
                :class="[isActive() ? 'text-primary-600 dark:text-primary-400' : '', open ? 'rotate-180' : '']"
            >
                <path fill-rule="evenodd" d="M5.22 8.22a.75.75 0 0 1 1.06 0L10 11.94l3.72-3.72a.75.75 0 1 1 1.06 1.06l-4.25 4.25a.75.75 0 0 1-1.06 0L5.22 9.28a.75.75 0 0 1 0-1.06Z" clip-rule="evenodd" />
            </svg>
        </button>

        <template x-teleport="body">
            <div
                x-show="open"
                x-cloak
                x-on:click.outside="open = false"
                x-on:resize.window="if (open) reposition()"
                :style="`position: fixed; top: ${top}px; left: ${left}px; width: 17.5rem; max-width: calc(100vw - 16px); z-index: 60;`"
                class="fi-dropdown-panel overflow-hidden rounded-xl bg-white text-sm shadow-xl ring-1 ring-gray-950/10 dark:bg-gray-900 dark:ring-white/10"
            >
                <div class="border-b border-gray-100 px-2.5 py-2 dark:border-white/10">
                    <div class="flex items-center gap-2 rounded-lg bg-gray-50 px-2.5 py-1.5 ring-1 ring-gray-200 focus-within:bg-white focus-within:ring-primary-500 dark:bg-white/5 dark:ring-white/10 dark:focus-within:bg-white/10 dark:focus-within:ring-primary-400">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" class="size-3.5 shrink-0 text-gray-400">
                            <path fill-rule="evenodd" d="M9 3.5a5.5 5.5 0 1 0 0 11 5.5 5.5 0 0 0 0-11ZM2 9a7 7 0 1 1 12.452 4.391l3.328 3.329a.75.75 0 1 1-1.06 1.06l-3.329-3.328A7 7 0 0 1 2 9Z" clip-rule="evenodd" />
                        </svg>
                        <input
                            type="text"
                            x-ref="searchInput"
                            x-model="search"
                            x-on:input.debounce.250ms="fetchOptions()"
                            x-on:keydown.enter.prevent="apply()"
                            placeholder="Cari nama dealer..."
                            class="w-full border-0 bg-transparent p-0 text-xs text-gray-900 placeholder:text-gray-400 focus:outline-none focus:ring-0 dark:text-white"
                        >
                        <button
                            type="button"
                            x-show="search !== ''"
                            x-on:click="search = ''; fetchOptions(); $refs.searchInput?.focus()"
                            class="text-gray-400 hover:text-gray-600 dark:hover:text-gray-200 cursor-pointer"
                            aria-label="Hapus pencarian"
                        >
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" class="size-3.5">
                                <path d="M6.28 5.22a.75.75 0 0 0-1.06 1.06L8.94 10l-3.72 3.72a.75.75 0 1 0 1.06 1.06L10 11.06l3.72 3.72a.75.75 0 1 0 1.06-1.06L11.06 10l3.72-3.72a.75.75 0 0 0-1.06-1.06L10 8.94 6.28 5.22Z" />
                            </svg>
                        </button>
                    </div>
                </div>

                <div class="flex items-center justify-between px-3 pt-2 pb-1 text-[11px] text-gray-500 dark:text-gray-400">
                    <div class="flex items-center gap-2">
                        <button type="button" x-on:click="selectAllVisible()" class="font-medium text-primary-600 hover:underline dark:text-primary-400 cursor-pointer">
                            Pilih semua
                        </button>
                        <span class="text-gray-300 dark:text-gray-600">·</span>
                        <button type="button" x-on:click="clearDraft()" class="hover:text-gray-700 hover:underline dark:hover:text-gray-200 cursor-pointer">
                            Kosongkan
                        </button>
                    </div>
                    <span x-show="draft.length > 0" x-text="draft.length + ' dipilih'" class="font-medium text-gray-700 dark:text-gray-300"></span>
                </div>

                <div style="max-height: 220px; overflow-y: auto;" class="px-1.5 pb-1.5">
                    <template x-if="loading">
                        <div class="py-5 text-center text-xs text-gray-400 dark:text-gray-500">Mencari dealer…</div>
                    </template>

                    <template x-if="!loading && visibleOptions().length === 0">
                        <div class="py-5 text-center text-xs text-gray-400 dark:text-gray-500">Tidak ada dealer yang cocok</div>
                    </template>

                    <template x-for="option in visibleOptions()" :key="option">
                        <button
                            type="button"
                            x-on:click="toggleOption(option)"
                            class="flex w-full items-center gap-2.5 rounded-lg px-2 py-1.5 text-left text-xs text-gray-700 transition hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-white/5 cursor-pointer"
                        >
                            <span
                                class="flex size-4 shrink-0 items-center justify-center rounded border transition"
                                :class="draft.includes(option)
                                    ? 'border-primary-600 bg-primary-600 text-white'
                                    : 'border-gray-300 bg-white dark:border-white/20 dark:bg-white/5'"
                            >
                                <svg x-show="draft.includes(option)" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16" fill="currentColor" class="size-3">
                                    <path fill-rule="evenodd" d="M12.416 3.376a.75.75 0 0 1 .208 1.04l-5 7.5a.75.75 0 0 1-1.154.114l-3-3a.75.75 0 0 1 1.06-1.06l2.353 2.353 4.493-6.74a.75.75 0 0 1 1.04-.207Z" clip-rule="evenodd" />
                                </svg>
                            </span>
                            <span class="truncate" :class="draft.includes(option) ? 'font-medium text-gray-950 dark:text-white' : ''" x-text="option" :title="option"></span>
                        </button>
                    </template>
                </div>

                <div class="flex items-center justify-between gap-2 border-t border-gray-100 bg-gray-50/70 px-3 py-2 dark:border-white/10 dark:bg-white/[0.02]">
                    <button
                        type="button"
                        x-on:click="resetFilter()"
                        class="text-xs font-medium text-gray-500 transition hover:text-danger-600 dark:text-gray-400 dark:hover:text-danger-400 cursor-pointer"
                    >
                        Reset
                    </button>

                    <div class="flex items-center gap-2">
                        <button
                            type="button"
                            x-on:click="open = false"
                            class="rounded-lg px-2.5 py-1 text-xs font-medium text-gray-600 transition hover:bg-gray-200/60 dark:text-gray-300 dark:hover:bg-white/10 cursor-pointer"
                        >
                            Batal
                        </button>
                        <button
                            type="button"
                            x-on:click="apply()"
                            class="rounded-lg bg-primary-600 px-3 py-1 text-xs font-semibold text-white shadow-xs transition hover:bg-primary-500 cursor-pointer"
                        >
                            Terapkan
                        </button>
                    </div>
                </div>
            </div>
        </template>
    </div>
</th>
