<div
    x-data="{
        open: false,
        src: '',
        label: '',
        show(url, title) {
            this.src = url;
            this.label = title || 'Preview Foto';
            this.open = true;
            this.$nextTick(() => this.$refs.dialog?.showModal());
        },
        close() {
            this.$refs.dialog?.close();
            this.open = false;
            this.src = '';
        },
    }"
    x-on:click.window="
        const img = $event.target.closest('img[data-po-photo]');
        if (!img || $event.metaKey || $event.ctrlKey || $event.shiftKey || $event.button !== 0) return;
        const link = img.closest('a[href]');
        if (!link) return;
        $event.preventDefault();
        show(link.href, img.dataset.label || img.alt);
    "
>
    <dialog
        x-ref="dialog"
        x-on:cancel.prevent="close()"
        x-on:click="if ($event.target === $refs.dialog) close()"
        class="fixed inset-0 m-auto max-h-[90dvh] w-[92vw] max-w-4xl overflow-hidden rounded-xl bg-gray-950 p-0 text-white shadow-2xl backdrop:bg-black/75"
    >
        <div class="flex items-center justify-between gap-4 border-b border-white/10 px-4 py-3">
            <span class="truncate text-sm font-medium" x-text="label"></span>
            <div class="flex shrink-0 items-center gap-2">
                <a
                    :href="src"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="rounded-md px-2.5 py-1 text-xs font-medium text-gray-200 hover:bg-white/10 hover:text-white"
                >
                    Buka tab baru
                </a>
                <button
                    type="button"
                    x-on:click="close()"
                    class="grid size-8 cursor-pointer place-items-center rounded-md text-gray-300 hover:bg-white/10 hover:text-white"
                    aria-label="Tutup"
                >
                    <x-heroicon-o-x-mark class="size-5" />
                </button>
            </div>
        </div>

        <div class="flex max-h-[calc(90dvh-3.5rem)] items-center justify-center bg-black/40 p-4">
            <img :src="src" :alt="label" class="max-h-[calc(90dvh-5.5rem)] w-auto max-w-full rounded-lg object-contain" />
        </div>
    </dialog>
</div>
