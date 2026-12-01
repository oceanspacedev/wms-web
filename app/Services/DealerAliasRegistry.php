<?php

namespace App\Services;

use App\Models\DealerAlias;
use Illuminate\Support\Facades\Cache;

/**
 * Daftar alias dealer untuk pencocokan surat jalan, dikelompokkan per nama dealer laporan. Disimpan di cache supaya
 * sinkron ribuan surat jalan tidak membaca tabel alias berulang kali; dibuang setiap alias berubah.
 */
class DealerAliasRegistry
{
    private const CACHE_KEY = 'dealer_aliases:by_report';

    /** @var array<string, list<string>>|null */
    private ?array $byReport = null;

    /**
     * Salah satu nama adalah nama laporan yang punya alias, dan nama lainnya ejaan alias kurir itu.
     */
    public function matches(?string $a, ?string $b): bool
    {
        $aliases = $this->byReport();
        if ($aliases === []) {
            return false;
        }

        foreach ([[$a, $b], [$b, $a]] as [$courier, $report]) {
            foreach ($aliases[DealerAlias::normalize($report)] ?? [] as $courierAlias) {
                if (DealerMatcher::isSameSpelling($courier, $courierAlias)) {
                    return true;
                }
            }
        }

        return false;
    }

    public function flush(): void
    {
        $this->byReport = null;
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * @return array<string, list<string>>
     */
    private function byReport(): array
    {
        return $this->byReport ??= Cache::rememberForever(self::CACHE_KEY, fn (): array => DealerAlias::query()
            ->get(['courier_dealer', 'report_dealer'])
            ->groupBy('report_dealer')
            ->map(fn ($rows): array => $rows->pluck('courier_dealer')->all())
            ->all());
    }
}
