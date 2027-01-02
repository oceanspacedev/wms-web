@if ($claim->category)
    <div>
        <dt class="text-slate-500">Jenis pengajuan</dt>
        <dd class="font-medium wrap-anywhere">{{ $claim->categoryLabel() }}</dd>
    </div>
@endif
@if (filled($damage = $claim->damageSummary()))
    <div>
        <dt class="text-slate-500">Jenis kerusakan</dt>
        <dd class="font-medium wrap-anywhere">{{ $damage }}</dd>
    </div>
@endif
@if (filled($claim->additional_data['requested_resolution'] ?? null))
    <div>
        <dt class="text-slate-500">Penyelesaian yang diajukan</dt>
        <dd class="font-medium wrap-anywhere">{{ $claim->additional_data['requested_resolution'] }}</dd>
    </div>
@endif
@foreach ($claim->additional_data ?? [] as $key => $value)
    @if (str_starts_with($key, 'extra_') && isset($claim->form_fields[$key]))
        <div>
            <dt class="text-slate-500">{{ $claim->form_fields[$key]['label'] }}</dt>
            <dd class="font-medium wrap-anywhere">{{ is_array($value) ? implode(', ', $value) : $value }}</dd>
        </div>
    @endif
@endforeach
