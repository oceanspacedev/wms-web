@php
    $items = [];
    if (isset($claim->evidence['signed_form'])) {
        $items[] = [
            'label' => 'Formulir bertanda tangan dan stempel',
            'url' => route('returns.evidence', [$claim, 'signed_form']),
            'video' => false,
        ];
    }
    if (isset($claim->evidence['inspection'])) {
        $items[] = [
            'label' => 'Foto hasil pemeriksaan',
            'url' => route('returns.evidence', [$claim, 'inspection']),
            'video' => false,
        ];
    }
    foreach (array_intersect_key($claim->submissionFields(), $claim->evidence ?? []) as $key => $field) {
        $items[] = [
            'label' => $field['label'],
            'url' => route('returns.evidence', [$claim, $key]),
            'video' => $field['type'] === 'video',
        ];
    }
@endphp

@if ($items)
    <div
        class="divide-y divide-gray-200 dark:divide-white/10"
        x-data="{
            items: @js($items),
            index: null,
            zoom: false,
            get active() { return this.items[this.index] },
            show(index) {
                this.$root.querySelectorAll('section video').forEach(video => video.pause())
                this.zoom = false
                this.index = (index + this.items.length) % this.items.length
                if (!this.$refs.preview.open) this.$refs.preview.showModal()
                this.$refs.stage.scrollTo(0, 0)
            },
        }"
    >
        @foreach (['Bukti foto' => false, 'Bukti video' => true] as $heading => $video)
            @php($group = array_filter($items, fn (array $item): bool => $item['video'] === $video))
            @if ($group)
                <section>
                    <h3>{{ $heading }}</h3>
                    <div @class(['grid gap-4 sm:grid-cols-2' => $video, 'grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-5' => ! $video])>
                        @foreach ($group as $index => $item)
                            @if ($video)
                                <div>
                                    <div class="relative">
                                        <video class="aspect-video max-h-44 w-full rounded-md bg-black" controls playsinline preload="metadata" src="{{ $item['url'] }}" aria-label="{{ $item['label'] }}"></video>
                                        <button type="button" class="absolute inset-x-0 top-0 bottom-12 cursor-zoom-in" aria-label="Pratinjau {{ $item['label'] }}" aria-haspopup="dialog" x-on:click="show({{ $index }})"></button>
                                    </div>
                                    <button type="button" class="mt-2 block cursor-pointer text-xs font-medium hover:underline" aria-haspopup="dialog" x-on:click="show({{ $index }})">{{ $item['label'] }}</button>
                                </div>
                            @else
                                <button type="button" class="group cursor-zoom-in self-start text-left" aria-haspopup="dialog" x-on:click="show({{ $index }})">
                                    <img class="aspect-4/3 w-full rounded-md border border-gray-200 bg-gray-50 object-contain group-hover:border-blue-500 dark:border-white/15 dark:bg-white/5" src="{{ $item['url'] }}" alt="">
                                    <span class="mt-2 block text-xs leading-4 font-medium group-hover:underline">{{ $item['label'] }}</span>
                                </button>
                            @endif
                        @endforeach
                    </div>
                </section>
            @endif
        @endforeach

        <dialog
            x-ref="preview"
            aria-label="Pratinjau bukti retur"
            class="return-preview"
            x-on:click.self="$refs.preview.close()"
            x-on:keydown.escape.stop.prevent="$refs.preview.close()"
            x-on:keydown.left.stop="if ($event.target.tagName !== 'VIDEO') show(index - 1)"
            x-on:keydown.right.stop="if ($event.target.tagName !== 'VIDEO') show(index + 1)"
            x-on:close="index = null"
        >
            <div class="flex items-center gap-2 px-3 py-2 sm:px-5">
                <p class="min-w-0 grow font-medium" aria-live="polite" x-text="active?.label"></p>
                <button type="button" aria-label="Tutup pratinjau" x-on:click="$refs.preview.close()">
                    <x-heroicon-o-x-mark class="size-5" />
                </button>
            </div>
            <div x-ref="stage" class="grid min-h-0 grow overflow-auto overscroll-contain bg-black">
                <template x-if="active && !active.video">
                    <img
                        x-bind:src="active.url"
                        x-bind:alt="active.label"
                        x-bind:class="zoom ? 'max-w-none cursor-zoom-out' : 'size-full min-h-0 cursor-zoom-in object-contain'"
                        class="m-auto"
                        x-on:click="zoom = !zoom"
                    >
                </template>
                <template x-if="active?.video">
                    <video x-bind:src="active.url" x-bind:aria-label="active.label" class="size-full min-h-0" controls autoplay playsinline></video>
                </template>
            </div>
            <div class="flex items-center justify-center gap-3 px-3 py-2">
                <button type="button" aria-label="Bukti sebelumnya" x-on:click="show(index - 1)" x-show="items.length > 1">
                    <x-heroicon-o-chevron-left class="size-5" />
                </button>
                <span class="text-sm tabular-nums" x-text="(index + 1) + ' / ' + items.length"></span>
                <button type="button" aria-label="Bukti berikutnya" x-on:click="show(index + 1)" x-show="items.length > 1">
                    <x-heroicon-o-chevron-right class="size-5" />
                </button>
                <button type="button" x-show="active && !active.video" x-on:click="zoom = !zoom" x-bind:aria-label="zoom ? 'Sesuaikan foto' : 'Perbesar foto'">
                    <x-heroicon-o-magnifying-glass-plus x-show="!zoom" class="size-5" />
                    <x-heroicon-o-magnifying-glass-minus x-show="zoom" class="size-5" />
                </button>
            </div>
        </dialog>
    </div>
@else
    <section>
        <h3>Bukti retur</h3>
        <p>Belum ada lampiran.</p>
    </section>
@endif
