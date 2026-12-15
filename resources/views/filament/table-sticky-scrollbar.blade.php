<script>
    (() => {
        if (window.__wmsStickyTableScrollbarInit) {
            return;
        }
        window.__wmsStickyTableScrollbarInit = true;

        let bar = null;
        let track = null;
        let activeTable = null;
        let syncingFromBar = false;
        let syncingFromTable = false;
        let rafId = null;

        const observedTables = new WeakSet();
        const resizeObserver = typeof ResizeObserver !== 'undefined'
            ? new ResizeObserver(() => scheduleUpdate())
            : null;

        function ensureBar() {
            if (bar && document.body.contains(bar)) {
                return;
            }

            bar = document.createElement('div');
            bar.className = 'wms-sticky-table-scrollbar';
            bar.setAttribute('aria-hidden', 'true');
            bar.hidden = true;

            track = document.createElement('div');
            track.className = 'wms-sticky-table-scrollbar-track';
            bar.appendChild(track);

            bar.addEventListener('scroll', () => {
                if (syncingFromTable || !activeTable) {
                    return;
                }

                syncingFromBar = true;
                activeTable.scrollLeft = bar.scrollLeft;
                requestAnimationFrame(() => {
                    syncingFromBar = false;
                });
            }, { passive: true });

            document.body.appendChild(bar);
        }

        function observeTable(el) {
            if (observedTables.has(el)) {
                return;
            }

            observedTables.add(el);

            el.addEventListener('scroll', () => {
                if (syncingFromBar || el !== activeTable || !bar) {
                    return;
                }

                syncingFromTable = true;
                bar.scrollLeft = el.scrollLeft;
                requestAnimationFrame(() => {
                    syncingFromTable = false;
                });
            }, { passive: true });

            if (resizeObserver) {
                resizeObserver.observe(el);

                const innerTable = el.querySelector('table');
                if (innerTable) {
                    resizeObserver.observe(innerTable);
                }
            }
        }

        function hasOpenModal() {
            const modals = document.querySelectorAll('.fi-modal-window');

            for (const modal of modals) {
                if (modal.offsetParent !== null) {
                    return true;
                }
            }

            return false;
        }

        function pickActiveTable() {
            const containers = document.querySelectorAll('.fi-ta-content-ctn');
            const modalOpen = hasOpenModal();
            let best = null;
            let bestOverlap = 0;

            for (const el of containers) {
                observeTable(el);

                if (el.offsetParent === null) {
                    continue;
                }

                // Jangan tampilkan scrollbar latar belakang ketika modal sedang terbuka
                if (modalOpen && !el.closest('.fi-modal-window')) {
                    continue;
                }

                if (el.scrollWidth <= el.clientWidth + 2) {
                    continue;
                }

                const rect = el.getBoundingClientRect();

                if (rect.width <= 0 || rect.height <= 0) {
                    continue;
                }

                // Tampilkan hanya jika bagian bawah tabel (scrollbar asli) masih di luar layar
                if (rect.top >= window.innerHeight - 48 || rect.bottom <= window.innerHeight + 2) {
                    continue;
                }

                const visibleTop = Math.max(0, rect.top);
                const visibleBottom = Math.min(window.innerHeight, rect.bottom);
                const overlap = Math.max(0, visibleBottom - visibleTop);

                if (overlap > bestOverlap) {
                    bestOverlap = overlap;
                    best = el;
                }
            }

            return best;
        }

        function update() {
            rafId = null;

            if (!document.body) {
                return;
            }

            ensureBar();

            const nextTable = pickActiveTable();

            if (!nextTable) {
                bar.hidden = true;
                activeTable = null;
                return;
            }

            const rect = nextTable.getBoundingClientRect();
            const left = Math.max(0, rect.left);
            const width = Math.max(0, Math.min(window.innerWidth - left, rect.width));

            bar.style.left = `${left}px`;
            bar.style.width = `${width}px`;
            track.style.width = `${nextTable.scrollWidth}px`;
            bar.hidden = false;

            const switched = activeTable !== nextTable;
            activeTable = nextTable;

            if (switched || Math.abs(bar.scrollLeft - nextTable.scrollLeft) > 1) {
                syncingFromTable = true;
                bar.scrollLeft = nextTable.scrollLeft;
                requestAnimationFrame(() => {
                    syncingFromTable = false;
                });
            }
        }

        function scheduleUpdate() {
            if (rafId !== null) {
                return;
            }

            rafId = requestAnimationFrame(update);
        }

        window.addEventListener('resize', scheduleUpdate, { passive: true });
        document.addEventListener('scroll', (event) => {
            if (event.target === bar || event.target === activeTable) {
                return;
            }

            scheduleUpdate();
        }, { capture: true, passive: true });
        document.addEventListener('livewire:navigated', scheduleUpdate);
        document.addEventListener('transitionend', scheduleUpdate, { passive: true });

        const mutationObserver = new MutationObserver((mutations) => {
            for (const mutation of mutations) {
                if (mutation.target === bar || mutation.target === track) {
                    continue;
                }

                scheduleUpdate();
                break;
            }
        });

        const start = () => {
            if (!document.body) {
                return;
            }

            ensureBar();

            if (resizeObserver) {
                resizeObserver.observe(document.documentElement);
            }

            mutationObserver.observe(document.body, {
                childList: true,
                subtree: true,
            });

            scheduleUpdate();
        };

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', start, { once: true });
        } else {
            start();
        }
    })();
</script>
