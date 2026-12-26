@use('App\Support\DealerReturnForm')
@use('App\Models\DealerReturn')
@extends('dealer-returns.layout', ['pageTitle' => $title ?? DealerReturnForm::TITLE, 'copyUrl' => $claim ? null : route('returns.create')])

@section('content')
    @php
        $uploads = array_filter($fields, fn (array $field): bool => in_array($field['type'], ['photo', 'video'], true));
        $groupQuestions = static fn (string $group): array => array_filter(
            array_diff_key($fields, $uploads),
            fn (array $field, string $key): bool => str_starts_with($key, 'extra_') && ($field['group'] ?? 'extra') === $group,
            ARRAY_FILTER_USE_BOTH,
        );
        $dealerExtras = $groupQuestions('dealer');
        $unitExtras = $groupQuestions('unit');
        $conditionExtras = $groupQuestions('condition');
        $questions = $groupQuestions('extra');
        $required = static fn (string $key): bool => ($fields[$key]['mode'] ?? null) === 'required';
        $eitherProof = ! $claim && isset($fields['damage'], $fields['issue']) && ! $required('damage') && ! $required('issue');
        $oldValue = static fn (string $key, ?string $default = null): ?string => is_string(old($key)) ? old($key) : $default;
    @endphp
    <h1 class="text-2xl font-semibold tracking-tight sm:text-3xl">{{ $claim ? 'Revisi '.$claim->number() : $title }}</h1>
    <p class="mt-2 text-sm leading-6 text-slate-600">
        {{ $claim ? $claim->dealer : $description }}
        <span class="whitespace-nowrap"><span class="text-red-600">*</span> Wajib diisi</span>
    </p>
    <form method="post" action="{{ $claim ? route('returns.revise', $claim->token) : route('returns.store') }}" enctype="multipart/form-data" class="return-form mt-7 text-sm">
        @csrf
        @if ($errors->any())
            <div role="alert" class="mb-6 border-l-2 border-red-600 bg-red-50 p-4 text-red-800">
                <strong>Periksa isian berikut dan pilih ulang berkas sebelum mengirim.</strong>
                @foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach
            </div>
        @endif
        @if ($claim)
            <section class="mb-6 border-l-2 border-amber-500 bg-amber-50 p-4">
                <strong>Catatan admin</strong>
                <p>{{ last($claim->history)['note'] }}</p>
                <p class="mt-2">{{ $claim->unitName() }} @if ($claim->imei) · IMEI {{ $claim->imei }} @endif</p>
            </section>
        @endif
        <section class="return-section">
            <h2>Data Dealer</h2>
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 sm:gap-5">
                @unless ($claim)
                    @foreach (['dealer' => 150, 'reported_dealer_code' => 100, 'address' => 500, 'city' => 100] as $key => $length)
                        @isset($fields[$key])
                            <label>{{ $fields[$key]['label'] }} @if ($required($key))<span class="text-red-600">*</span>@endif
                                <input name="{{ $key }}" @required($required($key)) maxlength="{{ $length }}"
                                    autocomplete="{{ ['dealer' => 'organization', 'address' => 'street-address', 'city' => 'address-level2'][$key] ?? 'off' }}" value="{{ $oldValue($key) }}">
                            </label>
                        @endisset
                    @endforeach
                @endunless
                <label>{{ $fields['pic']['label'] ?? 'Nama PIC' }} <span class="text-red-600">*</span>
                    <input required name="pic" autocomplete="name" maxlength="120" value="{{ $oldValue('pic', $claim?->pic) }}">
                </label>
                <label>{{ $fields['phone']['label'] ?? 'No. HP / WhatsApp' }} <span class="text-red-600">*</span>
                    <input required name="phone" type="tel" autocomplete="tel" value="{{ $oldValue('phone', $claim?->phone) }}" placeholder="081234567890">
                </label>
                @if (! $claim && isset($fields['sales_name']))
                    <label>{{ $fields['sales_name']['label'] }} @if ($required('sales_name'))<span class="text-red-600">*</span>@endif
                        <input name="sales_name" @required($required('sales_name')) maxlength="120" value="{{ $oldValue('sales_name') }}">
                    </label>
                @endif
                @if (! $claim && $dealerExtras)
                    @include('dealer-returns.extra-fields', ['items' => $dealerExtras, 'inGrid' => true])
                @endif
            </div>
        </section>
        @unless ($claim)
            <section class="return-section">
                <h2>Data Barang</h2>
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 sm:gap-5">
                    @foreach (['brand', 'product', 'color', 'memory', 'serial_number', 'invoice'] as $key)
                        @continue(! isset($fields[$key]))
                        <label>{{ $fields[$key]['label'] }}
                            @if ($required($key)) <span class="text-red-600">*</span> @endif
                            <input name="{{ $key }}" @required($required($key)) maxlength="{{ $key === 'product' ? 150 : 100 }}" value="{{ $oldValue($key) }}">
                        </label>
                    @endforeach
                    <div class="grid grid-cols-1 gap-4 sm:col-span-2 sm:grid-cols-3">
                        @foreach (['purchased_at', 'activated_at', 'damage_discovered_at'] as $key)
                            @continue(! isset($fields[$key]))
                            <label>{{ $fields[$key]['label'] }}
                                @if ($required($key)) <span class="text-red-600">*</span> @endif
                                <input name="{{ $key }}" @required($required($key)) type="date" max="{{ today()->toDateString() }}" value="{{ $oldValue($key) }}"
                                    @if ($key === 'purchased_at') min="{{ today()->subDays(DealerReturn::MAX_DAYS)->toDateString() }}" @endif>
                                @if ($key === 'purchased_at')
                                    <span class="mt-1 block text-xs font-normal text-slate-500">Maksimal {{ DealerReturn::MAX_DAYS }} hari sejak pembelian.</span>
                                @endif
                            </label>
                        @endforeach
                    </div>
                    @foreach (['imei', 'imei_2'] as $key)
                        @continue(! isset($fields[$key]))
                        <label>{{ $fields[$key]['label'] }} @if ($required($key)) <span class="text-red-600">*</span> @endif
                            <input name="{{ $key }}" @required($required($key)) inputmode="numeric" pattern="[0-9]{15}" maxlength="15" value="{{ $oldValue($key) }}" placeholder="15 digit">
                        </label>
                    @endforeach
                    <p class="-mt-2 text-xs text-slate-600 sm:col-span-2">Cek IMEI dengan menekan <strong>*#06#</strong> atau lihat label pada dus.</p>
                    @if ($unitExtras)
                        @include('dealer-returns.extra-fields', ['items' => $unitExtras, 'inGrid' => true])
                    @endif
                </div>
            </section>
            @isset($fields['damage_types'])
            <section class="return-section">
                <h2>{{ $fields['damage_types']['label'] }} @if ($required('damage_types'))<span class="text-red-600">*</span>@endif</h2>
                @include('dealer-returns.choices', ['name' => 'damage_types', 'heading' => true])
                <label data-follow-up="Lainnya">Kerusakan lainnya <span class="text-red-600">*</span>
                    <input name="other_damage" maxlength="255" value="{{ $oldValue('other_damage') }}">
                </label>
            </section>
            @endisset
        @endunless
        @isset($fields['complaint'])
            <section class="return-section">
                <h2><label for="complaint">{{ $fields['complaint']['label'] }} @if ($required('complaint'))<span class="text-red-600">*</span>@endif</label></h2>
                <div>
                    <p id="complaint-hint" class="mb-2 text-slate-600">Jelaskan gejala, kapan terjadi, dan seberapa sering.</p>
                    <textarea id="complaint" aria-describedby="complaint-hint" name="complaint" rows="4" maxlength="3000" @required($fields['complaint']['mode'] === 'required')>{{ $oldValue('complaint', $claim?->complaint) }}</textarea>
                </div>
            </section>
        @endisset
        @unless ($claim)
            @if ($conditionExtras || array_intersect(['unit_status', 'physical_condition', 'included_items', 'serviced', 'account_checks'], array_keys($fields)))
            <section class="return-section">
                <h2>Kondisi dan Kelengkapan Unit</h2>
                @foreach (['unit_status', 'physical_condition', 'included_items', 'serviced'] as $name)
                    @continue(! isset($fields[$name]))
                    @include('dealer-returns.choices', ['name' => $name])
                @endforeach
                @isset($fields['serviced'])
                <label data-follow-up="Pernah">Tempat servis <span class="text-red-600">*</span>
                    <input name="service_location" maxlength="255" value="{{ $oldValue('service_location') }}">
                </label>
                @endisset
                @includeWhen(isset($fields['account_checks']), 'dealer-returns.choices', ['name' => 'account_checks'])
                @if ($conditionExtras)
                    @include('dealer-returns.extra-fields', ['items' => $conditionExtras])
                @endif
            </section>
            @endif
            @isset($fields['requested_resolution'])
            <section class="return-section">
                <h2>{{ $fields['requested_resolution']['label'] }} @if ($required('requested_resolution'))<span class="text-red-600">*</span>@endif</h2>
                @include('dealer-returns.choices', ['name' => 'requested_resolution', 'heading' => true])
            </section>
            @endisset
            @if ($questions)
                <section class="return-section">
                    <h2>Informasi tambahan</h2>
                    @include('dealer-returns.extra-fields', ['items' => $questions])
                </section>
            @endif
        @endunless
        @if ($uploads)
            <section class="return-section">
                <div>
                    <h2>Lampiran</h2>
                    @if ($claim)
                        <p>Pilih hanya berkas pengganti. Bukti lainnya tetap tersimpan.</p>
                    @elseif ($eitherProof)
                        <p>Lampirkan minimal satu bukti berupa {{ $fields['damage']['label'] }} atau {{ $fields['issue']['label'] }}.</p>
                    @endif
                    <p>JPG atau PNG maksimal 5 MB per foto. Video MP4 atau MOV. Total maksimal 99 MB.</p>
                </div>
                <div class="min-w-0 space-y-5">
                    <div id="proof-photos" class="proof-grid">
                        @foreach ($uploads as $key => $definition)
                            @php($video = $definition['type'] === 'video')
                            @php($label = $definition['label'])
                            <div data-proof class="flex min-w-0 flex-col gap-2 wrap-anywhere">
                                <label for="proof-{{ $key }}" class="grow cursor-pointer text-xs sm:text-sm">
                                    {{ $label }} @if (! $claim && $definition['mode'] === 'required')<span class="text-red-600">*</span>@endif
                                </label>
                                @if ($video)
                                    <video hidden controls playsinline preload="metadata" aria-label="{{ $label }}" class="aspect-video w-full rounded-md bg-slate-950"></video>
                                @else
                                    <img hidden alt="{{ $label }}" class="h-28 w-full rounded-md border border-slate-200 bg-slate-50 object-contain sm:h-24">
                                @endif
                                <div class="flex items-center justify-between gap-2">
                                    <label class="proof-picker">
                                        <span data-choose aria-hidden="true">{{ $video ? 'Pilih video' : 'Pilih foto' }}</span>
                                        <span data-replace hidden>Ganti</span>
                                        <input @required(! $claim && $definition['mode'] === 'required') id="proof-{{ $key }}" class="absolute inset-0 size-full cursor-pointer opacity-0" type="file" name="{{ $key }}"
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
        @endif
        @unless ($claim)
            <section class="return-section">
                <h2>Pernyataan Dealer</h2>
                <p class="leading-6 text-slate-700">{{ DealerReturnForm::DECLARATION }}</p>
                <label class="return-option">
                    <input type="checkbox" required name="declaration" value="1" @checked($oldValue('declaration') === '1')>
                    <span>Saya menyetujui pernyataan di atas. <span class="text-red-600">*</span></span>
                </label>
            </section>
        @endunless
        <div class="flex flex-col gap-4 pt-6 sm:flex-row sm:items-center sm:justify-between sm:gap-5">
            <p class="max-w-md leading-6 text-slate-600">Admin gudang akan memeriksa pengajuan Anda. Jika disetujui, Anda akan menerima formulir PDF yang sudah terisi dan tautan unggah foto melalui WhatsApp.</p>
            <button class="w-full shrink-0 cursor-pointer rounded-md bg-amber-500 px-6 py-3 font-semibold text-slate-950 shadow-xs transition hover:bg-amber-400 disabled:opacity-60 sm:w-auto" type="submit">
                {{ $claim ? 'Kirim revisi' : 'Kirim pengajuan' }}
            </button>
        </div>
    </form>
<script>
    const form = document.querySelector('form');
    const files = [...form.querySelectorAll('[type=file]')];

    function updateFollowUps() {
        for (const label of form.querySelectorAll('[data-follow-up]')) {
            const name = label.dataset.followUp === 'Pernah' ? 'serviced' : 'damage_types[]';
            const selected = form.querySelector('input[name="' + name + '"][value="' + label.dataset.followUp + '"]:checked');
            const input = label.querySelector('input');
            label.hidden = input.disabled = !selected;
            input.required = Boolean(selected);
        }
    }

    function updateProofRequirement() {
        if (@js($eitherProof)) {
            form.elements.damage.required = !form.elements.issue.files.length;
        }
    }

    form.addEventListener('change', updateFollowUps);
    updateFollowUps();
    for (const group of form.querySelectorAll('[data-required-group]')) {
        const first = group.querySelector('input');
        const validate = () => first.required = !group.querySelector('input:checked');
        group.addEventListener('change', validate);
        validate();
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
            updateProofRequirement();
        }

        input.addEventListener('change', showSelection);
        remove.addEventListener('click', () => {
            input.value = '';
            showSelection();
            input.focus();
        });
        if (input.files.length) showSelection();
    }
    updateProofRequirement();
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
@endsection
