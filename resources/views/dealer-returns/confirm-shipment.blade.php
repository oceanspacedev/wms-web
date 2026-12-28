<form method="post" action="{{ $confirmationUrl }}" class="space-y-3 border-t border-slate-200 pt-4">
    @csrf
    @error('decision')
        <p role="alert" class="text-red-700">{{ $message }}</p>
    @enderror
    <p>Pilih <strong>Setuju</strong> untuk mengirim unit atau <strong>Tolak</strong> untuk membatalkan retur. Keputusan Anda akan tercatat dan tidak bisa diubah.</p>
    <div class="flex gap-3">
        <button type="submit" name="decision" value="approve"
                class="flex-1 cursor-pointer rounded-md bg-[#1f4e79] px-5 py-3 font-semibold text-white hover:bg-blue-950 sm:flex-none">Setuju</button>
        <button type="submit" name="decision" value="decline"
                onclick="return confirm('Batalkan retur {{ $claim->number() }}? Unit tidak perlu dikirim.')"
                class="flex-1 cursor-pointer rounded-md border border-red-300 bg-white px-5 py-3 font-semibold text-red-700 hover:bg-red-50 sm:flex-none">Tolak</button>
    </div>
</form>
