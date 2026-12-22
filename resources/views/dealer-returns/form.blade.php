@use('App\Models\DealerReturn')
@extends('dealer-returns.layout', ['pageTitle' => 'Pengajuan retur dealer', 'copyUrl' => $claim ? null : route('returns.create')])

@section('content')
    @php
        $fields = array_replace([], ...array_values($configurations));
        $uploads = array_filter($fields, fn (array $field): bool => in_array($field['type'], ['photo', 'video'], true));
        $oldValue = static fn (string $key, ?string $default = null): ?string => is_string(old($key)) ? old($key) : $default;
        $inputs = array_diff_key($fields, $uploads, ['complaint' => true]);
    @endphp
    <h1 class="text-2xl font-semibold tracking-tight sm:text-3xl lg:text-4xl">{{ $claim ? 'Revisi '.$claim->number() : 'Pengajuan retur' }}</h1>
    <p class="mt-2.5 mb-6 text-sm leading-6 text-pretty wrap-anywhere text-slate-600 sm:mt-3 sm:mb-10 sm:text-base">
        @if ($claim)
            {{ $claim->dealer }}
        @else
            Ajukan satu unit per formulir. Pilih kategori retur untuk melihat kolom dan bukti yang perlu dilengkapi.
        @endif
    </p>
    @if (! $claim && empty($categories))
        <p role="status" class="border-t border-slate-200 py-6">Belum ada kategori retur aktif. Silakan hubungi admin.</p>
    @else
    <form method="post" action="{{ $claim ? route('returns.revise', $claim->token) : route('returns.store') }}" enctype="multipart/form-data" class="w-full min-w-0 text-sm">
        @csrf
        @if($errors->any())
            <div role="alert" class="mb-6 border-l-2 border-red-600 bg-red-50 p-4 text-red-800">
                <strong>Periksa isian berikut dan pilih ulang berkas sebelum mengirim.</strong>
                @foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach
            </div>
        @endif
        @if($claim)
            <section class="mb-6 border-l-2 border-amber-500 bg-amber-50 p-4">
                <strong>Catatan admin</strong>
                <p>{{ last($claim->history)['note'] }}</p>
                <p class="mt-2">{{ $claim->categoryLabel() }} · {{ $claim->unitName() }} @if ($claim->imei) · IMEI {{ $claim->imei }} @endif</p>
            </section>
        @endif
        <section class="return-section">
            <div>
                <h2>Kontak dealer</h2>
                <p>Gunakan nomor WhatsApp aktif untuk notifikasi dan melacak status pengajuan retur.</p>
            </div>
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 sm:gap-5">
                @unless ($claim)
                    <label class="sm:col-span-2">Nama toko atau dealer <span class="text-red-600" aria-hidden="true">*</span>
                        <input required name="dealer" maxlength="150" autocomplete="organization" value="{{ $oldValue('dealer') }}" placeholder="Nama toko sesuai faktur">
                    </label>
                @endunless
                <label>Nama PIC <span class="text-red-600" aria-hidden="true">*</span>
                    <input required name="pic" autocomplete="name" maxlength="120" value="{{ $oldValue('pic', $claim?->pic) }}" placeholder="Nama lengkap">
                </label>
                <label>Nomor WhatsApp <span class="text-red-600" aria-hidden="true">*</span>
                    <input required name="phone" type="tel" autocomplete="tel" value="{{ $oldValue('phone', $claim?->phone) }}" placeholder="081234567890">
                </label>
            </div>
        </section>
        @unless ($claim)
            <section class="return-section">
                <div>
                    <h2>Pembelian dan unit</h2>
                    <p>Pilih kategori sesuai alasan retur. Kolom bertanda <span class="text-red-600">*</span> wajib diisi.</p>
                </div>
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 sm:gap-5">
                    <fieldset class="w-full min-w-0 sm:col-span-2">
                        <legend class="font-medium text-slate-700">Kategori retur <span class="text-red-600" aria-hidden="true">*</span></legend>
                        <div class="mt-2 grid grid-cols-1 gap-2.5 sm:grid-cols-2">
                            @foreach ($categories as $key => $category)
                                <label class="flex w-full min-w-0 cursor-pointer items-start gap-3 rounded-md border border-slate-300 bg-white p-3 transition hover:border-amber-400 has-[:checked]:border-amber-500 has-[:checked]:bg-amber-50/70 has-[:checked]:ring-1 has-[:checked]:ring-amber-500">
                                    <input type="radio" name="category" value="{{ $key }}" data-earliest-purchase="{{ $category->earliestPurchaseDate() }}" required @checked(old('category') === $key)
                                           class="mt-0.5 size-4 shrink-0 accent-amber-500">
                                    <span class="min-w-0 wrap-anywhere">
                                        <span class="block text-sm font-semibold text-slate-900">{{ $category->label() }}</span>
                                        <span class="mt-1 block text-xs leading-relaxed font-normal text-slate-600">{{ $category->description }}</span>
                                    </span>
                                </label>
                            @endforeach
                        </div>
                    </fieldset>
                    @foreach ($categories as $category)
                        @if ($category->activeChildren->isNotEmpty())
                            <label hidden data-parent="{{ $category->code }}" class="sm:col-span-2">
                                Subkategori {{ $category->code }} <span class="text-red-600" aria-hidden="true">*</span>
                                <select name="subcategory" disabled>
                                    <option value="">Pilih subkategori</option>
                                    @foreach ($category->activeChildren as $child)
                                        <option value="{{ $child->code }}" data-description="{{ $child->description }}" @selected(old('subcategory') === $child->code)>{{ $child->label() }}</option>
                                    @endforeach
                                </select>
                                <span data-description-text class="mt-1 block text-xs font-normal text-slate-600 wrap-anywhere"></span>
                            </label>
                        @endif
                    @endforeach
                    @foreach ($inputs as $field => $definition)
                        <label data-field hidden class="wrap-anywhere">
                            {{ $definition['label'] }} <span data-required aria-hidden="true" class="text-red-600"></span>
                            <input disabled name="{{ $field }}" value="{{ $oldValue($field) }}"
                                @if ($definition['type'] === 'date') type="date"
                                    @if (in_array($field, ['purchased_at', 'sold_at'], true)) max="{{ today()->toDateString() }}" @endif
                                @elseif ($field === 'invoice') placeholder="Nomor pada faktur" maxlength="100"
                                @elseif ($field === 'brand') placeholder="Contoh Xiaomi" maxlength="100"
                                @elseif ($field === 'imei') inputmode="numeric" pattern="[0-9]{15}" maxlength="15" placeholder="15 digit"
                                @elseif ($field === 'product') placeholder="Redmi Note 14, hitam, 8/256 GB" maxlength="150"
                                @else maxlength="255" @endif>
                            @if ($field === 'purchased_at')
                                <output id="age" class="text-xs font-normal text-slate-600"></output>
                            @endif
                        </label>
                    @endforeach
                </div>
            </section>
        @endunless
        @if (isset($fields['complaint']))
            <section class="return-section" data-field hidden>
                <div>
                    <h2><label for="complaint">Kronologi kendala <span data-required aria-hidden="true" class="text-red-600"></span></label></h2>
                    <p>Jelaskan kapan kendala muncul dan bagaimana kondisi unit saat itu.</p>
                </div>
                <textarea id="complaint" name="complaint" rows="4" maxlength="3000" disabled placeholder="Tuliskan kronologi singkat">{{ $oldValue('complaint', $claim?->complaint) }}</textarea>
            </section>
        @endif
        <section class="return-section" id="proof-section" hidden>
            <div>
                <h2 id="proof-title">Bukti retur</h2>
                <p><span id="photo-hint">Foto JPG atau PNG maksimal 5 MB per foto.</span> <span id="video-hint">Video MP4 atau MOV.</span> Total maksimal 99 MB.</p>
                @if ($claim)
                    <p>Pilih hanya berkas pengganti. Bukti lainnya tetap tersimpan.</p>
                @else
                    <p><output id="proof-progress" class="font-medium text-slate-900" aria-live="polite">Pilih kategori retur untuk melihat semua bukti wajib.</output></p>
                @endif
            </div>
            <div class="min-w-0 space-y-5">
                <div id="proof-photos" class="proof-grid">
                    @foreach ($uploads as $key => $definition)
                        @php($video = $definition['type'] === 'video')
                        @php($label = $definition['label'])
                        <div data-proof data-field hidden class="flex min-w-0 flex-col gap-2 wrap-anywhere">
                            <label for="proof-{{ $key }}" class="grow cursor-pointer text-xs sm:text-sm">
                                {{ $label }} <span data-required aria-hidden="true" class="text-red-600"></span>
                            </label>
                            @if ($video)
                                <video hidden controls playsinline preload="metadata" aria-label="{{ $label }}" class="aspect-video w-full rounded-md bg-slate-950"></video>
                            @else
                                <img hidden alt="{{ $label }}" class="h-28 w-full rounded-md border border-slate-200 bg-slate-50 object-contain sm:h-24">
                            @endif
                            <div class="flex items-center justify-between gap-2">
                                <label class="proof-picker">
                                    <span data-choose aria-hidden="true">+&nbsp; {{ $video ? 'Pilih video' : 'Pilih foto' }}</span>
                                    <span data-replace hidden>Ganti</span>
                                    <input disabled id="proof-{{ $key }}" class="absolute inset-0 size-full cursor-pointer opacity-0" type="file" name="{{ $key }}"
                                           accept="{{ $video ? 'video/mp4,video/quicktime' : 'image/jpeg,image/png' }}">
                                </label>
                                <button type="button" hidden data-remove aria-label="Hapus {{ $label }}" class="cursor-pointer py-1 text-xs font-medium text-red-700 hover:underline">Hapus</button>
                            </div>
                            <p data-error hidden class="text-xs text-red-700" role="alert"></p>
                        </div>
                    @endforeach
                </div>
            </div>
        </section>
        <div class="flex flex-col gap-4 border-t border-slate-200 pt-6 sm:flex-row sm:items-center sm:justify-between sm:gap-5">
            <p class="max-w-md leading-6 text-slate-600">Simpan tautan status setelah mengirim pengajuan. Tunggu persetujuan admin sebelum mengirim unit.</p>
            <button class="w-full shrink-0 cursor-pointer rounded-md bg-amber-500 px-6 py-3 font-semibold text-slate-950 shadow-xs transition hover:bg-amber-400 disabled:opacity-60 sm:w-auto" type="submit">
                {{ $claim ? 'Kirim revisi' : 'Kirim pengajuan' }}
            </button>
        </div>
    </form>
<script>
    const form = document.querySelector('form');
    const files = [...form.querySelectorAll('[type=file]')];
    const configurations = @js($configurations);
    const purchase = form.elements.purchased_at;
    const progress = document.querySelector('#proof-progress');
    const categoryInputs = [...form.querySelectorAll('input[name="category"]')];

    function updateProgress() {
        if (!progress) return;
        const required = files.filter(input => input.required);
        const complete = required.filter(input => input.files.length && input.validity.valid).length;
        progress.textContent = required.length
            ? complete + ' dari ' + required.length + ' bukti wajib lengkap'
            : 'Semua bukti bersifat opsional.';
    }

    function updateDates() {
        if (form.elements.sold_at) {
            form.elements.sold_at.min = purchase && !purchase.disabled ? purchase.value : '';
        }
        if (!purchase) return;
        document.querySelector('#age').textContent = purchase.value && purchase.validity.valid
            ? Math.round((Date.parse(purchase.max) - purchase.valueAsNumber) / 86400000) + ' hari sejak pembelian'
            : (purchase.min ? 'Maksimal {{ DealerReturn::MAX_DAYS }} hari sejak pembelian.' : 'Pembelian lebih dari {{ DealerReturn::MAX_DAYS }} hari diperbolehkan.');
    }

    function updateRequirements() {
        const choice = categoryInputs.find(input => input.checked);
        const category = choice?.value ?? @js($claim?->category ?? '');
        if (purchase) purchase.min = choice?.dataset.earliestPurchase ?? '';
        let selected = category;
        for (const group of form.querySelectorAll('[data-parent]')) {
            const select = group.querySelector('select');
            const active = group.dataset.parent === category;
            group.hidden = select.disabled = !active;
            select.required = active;
            if (active) {
                selected = select.value;
                group.querySelector('[data-description-text]').textContent = select.selectedOptions[0]?.dataset.description ?? '';
            }
        }
        const fields = configurations[selected] ?? {};
        for (const slot of form.querySelectorAll('[data-field]')) {
            const input = slot.querySelector('input, textarea');
            const field = fields[input.name];
            slot.hidden = input.disabled = !field;
            input.required = field?.mode === 'required' && (input.type !== 'file' || categoryInputs.length > 0);
            slot.querySelector('[data-required]').textContent = input.required ? '*' : '';
            if (input.disabled && input.files?.length) {
                input.value = '';
                input.dispatchEvent(new Event('change'));
            }
        }
        const types = Object.values(fields).map(field => field.type);
        const photos = types.includes('photo');
        const videos = types.includes('video');
        document.querySelector('#proof-section').hidden = !photos && !videos;
        document.querySelector('#photo-hint').hidden = !photos;
        document.querySelector('#video-hint').hidden = !videos;
        document.querySelector('#proof-title').textContent = photos && videos ? 'Foto dan video bukti' : (photos ? 'Foto bukti' : 'Video bukti');
        updateDates();
        updateProgress();
    }

    purchase?.addEventListener('change', updateDates);
    for (const choice of form.querySelectorAll('[name="category"], [name="subcategory"]')) {
        choice.addEventListener('change', updateRequirements);
    }

    for (const input of files) {
        const slot = input.closest('[data-proof]');
        const preview = slot.querySelector('img,video');
        const remove = slot.querySelector('[data-remove]');
        const error = slot.querySelector('[data-error]');

        function showSelection() {
            if (preview.src) {
                URL.revokeObjectURL(preview.src);
                preview.removeAttribute('src');
                if (preview.tagName === 'VIDEO') preview.load();
            }
            const file = input.files[0];
            let message = '';
            if (file?.type && !input.accept.split(',').includes(file.type)) {
                message = preview.tagName === 'IMG' ? 'Pilih foto JPG atau PNG.' : 'Pilih video MP4 atau MOV.';
            } else if (file && preview.tagName === 'IMG' && file.size > 5 * 1024 * 1024) {
                message = 'Foto maksimal 5 MB.';
            }
            input.setCustomValidity(message);
            error.textContent = message;
            error.hidden = !message;
            slot.toggleAttribute('data-selected', Boolean(file));
            slot.querySelector('[data-choose]').hidden = Boolean(file);
            slot.querySelector('[data-replace]').hidden = !file;
            remove.hidden = !file;
            preview.hidden = !file || Boolean(message);
            if (!preview.hidden) preview.src = URL.createObjectURL(file);
            updateProgress();
        }

        input.addEventListener('change', showSelection);
        remove.addEventListener('click', () => {
            input.value = '';
            showSelection();
            input.focus();
        });
        if (input.files.length) showSelection();
    }
    updateRequirements();
    form.onsubmit = event => {
        if (files.filter(input => !input.disabled).reduce((sum,input)=>sum+(input.files[0]?.size || 0),0) > 99*1024*1024) {
            event.preventDefault();
            alert('Total berkas maksimal 99 MB.');
            return;
        }
        const button = form.querySelector('[type=submit]');
        button.disabled = true;
        button.textContent = 'Mengirim pengajuan…';
    };
</script>
    @endif
@endsection
