<ol class="list-decimal space-y-1 pl-5 text-slate-700">
    <li>Cetak formulir dan minta dealer serta sales menandatanganinya. Bubuhkan stempel dealer.</li>
    <li>Foto seluruh halaman yang memuat tanda tangan dan nomor retur. Biarkan kolom penerima gudang kosong.</li>
    <li>Unggah foto di bawah ini. Setelah status menjadi <strong>Siap dikirim</strong>, kirim unit beserta formulir asli.</li>
</ol>
<form method="post" action="{{ $uploadUrl }}" enctype="multipart/form-data" id="signed-return" class="space-y-4 border-t border-slate-200 pt-5">
    @csrf
    @if ($errors->any())
        <div role="alert" class="border-l-2 border-red-600 bg-red-50 p-3 text-red-800">
            @foreach ($errors->all() as $error)
                <p>{{ $error }}</p>
            @endforeach
        </div>
    @endif
    <div>
        <label for="signed-form" class="font-semibold">Foto formulir bertanda tangan dan stempel</label>
        <p id="photo-limit" class="text-xs text-slate-600">Satu foto JPG atau PNG, maksimal 5 MB.</p>
        <input id="signed-form" name="signed_form" type="file" required accept="image/jpeg,image/png" aria-describedby="photo-limit"
               class="mt-3 block w-full cursor-pointer truncate text-slate-600 file:mr-3 file:cursor-pointer file:rounded-md file:border file:border-slate-300 file:px-4 file:py-2 file:font-medium file:text-slate-800 hover:file:bg-slate-50">
        <img id="signed-preview" alt="Pratinjau foto formulir" hidden class="mt-4 max-h-96 w-full rounded-md bg-slate-50 object-contain">
        <p id="photo-error" hidden role="alert" class="mt-2 text-red-700"></p>
    </div>
    <label class="flex cursor-pointer items-start gap-3">
        <input type="checkbox" name="confirmed" value="1" required class="mt-1 size-4 shrink-0 accent-[#1f4e79]">
        <span>Tanda tangan dealer dan sales serta stempel dealer terlihat jelas pada foto ini.</span>
    </label>
    <button type="submit" class="w-full cursor-pointer rounded-md bg-amber-500 px-5 py-3 font-semibold text-slate-950 hover:bg-amber-400 disabled:opacity-60 sm:w-auto">Unggah foto formulir</button>
</form>
<script>
    const signedForm = document.getElementById('signed-return');
    const photo = signedForm.elements.signed_form;
    const preview = document.getElementById('signed-preview');
    const error = document.getElementById('photo-error');

    photo.addEventListener('change', () => {
        signedForm.elements.confirmed.checked = false;
        if (preview.src) URL.revokeObjectURL(preview.src);
        preview.removeAttribute('src');
        const file = photo.files[0];
        let message = '';
        if (file?.type && !photo.accept.split(',').includes(file.type)) {
            message = 'Gunakan foto berformat JPG atau PNG.';
        } else if (file && file.size > 5 * 1024 * 1024) {
            message = 'Ukuran foto maksimal 5 MB.';
        }
        photo.setCustomValidity(message);
        error.textContent = message;
        error.hidden = !message;
        preview.hidden = !file || Boolean(message);
        if (!preview.hidden) preview.src = URL.createObjectURL(file);
    });

    signedForm.addEventListener('submit', () => {
        const button = signedForm.querySelector('button[type=submit]');
        button.disabled = true;
        button.textContent = 'Mengunggah foto…';
    });
</script>
