@use('App\Models\DealerReturn')
<span @class([
    'inline-flex items-center gap-2 text-sm font-semibold',
    'text-emerald-700' => in_array($status, ['approved', 'completed'], true),
    'text-red-700' => in_array($status, ['rejected', 'cancelled'], true),
    'text-amber-800' => $status === 'pending',
    'text-blue-700' => ! in_array($status, ['approved', 'completed', 'rejected', 'cancelled', 'pending'], true),
])>
    <span aria-hidden="true" class="size-2 shrink-0 rounded-full bg-current"></span>
    {{ DealerReturn::STATUSES[$status] }}
</span>
