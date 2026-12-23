<span class="flex flex-wrap items-center gap-x-5 gap-y-1.5 text-sm text-gray-600 dark:text-gray-400">
    @if ($company)
        <span class="font-medium text-gray-900 dark:text-gray-100">{{ $company }}</span>
    @endif

    @if ($stockDate)
        <span class="inline-flex items-center gap-1.5">
            <x-heroicon-o-calendar-days class="size-4 shrink-0 text-gray-400" aria-hidden="true" />
            <span class="first-letter:uppercase">{{ $stockDate }}</span>
        </span>
    @endif

    @if ($salesPeriod)
        <span class="inline-flex items-center gap-1.5">
            <x-heroicon-o-chart-bar class="size-4 shrink-0 text-gray-400" aria-hidden="true" />
            <span class="first-letter:uppercase">{{ $salesPeriod }}</span>
        </span>
    @endif

    <span class="inline-flex items-center gap-1.5">
        <x-heroicon-o-cube class="size-4 shrink-0 text-gray-400" aria-hidden="true" />
        {{ $scope }}
    </span>
</span>
