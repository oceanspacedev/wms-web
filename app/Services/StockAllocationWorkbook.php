<?php

namespace App\Services;

use App\Jobs\PrepareStockAllocationWorkbook;
use App\Models\BadanUsaha;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use UnexpectedValueException;

class StockAllocationWorkbook
{
    public function __construct(
        private XlsxReader $reader,
        private StockReportReader $stocks,
        private CsaExcelParserService $sales,
        private BadanUsahaResolver $companies,
    ) {}

    public function needsQueue(string $path): bool
    {
        return filesize($path) >= 5 * 1024 * 1024;
    }

    public function cacheKey(string $path, ?int $selectedId): string
    {
        return 'allocation-workbook:'.auth()->id().':'.$selectedId.':'.hash('sha256', $path.hash_file('sha256', $path));
    }

    public function queuePreview(string $path, ?int $selectedId): string
    {
        $key = $this->cacheKey($path, $selectedId);
        if (Cache::add($key.':status', ['queued_at' => now()->getTimestamp()], 600)) {
            try {
                PrepareStockAllocationWorkbook::dispatch($path, $selectedId, $key);
            } catch (\Throwable $exception) {
                Cache::forget($key.':status');
                throw $exception;
            }
        }

        return $key;
    }

    /**
     * @return array{reports: array<int, array<string, mixed>>, warnings: list<string>, dos?: list<array<string, mixed>>}
     */
    public function prepared(string $key): array
    {
        $parsed = Cache::get($key);
        if ($parsed === null) {
            throw new RuntimeException('Pratinjau sudah kedaluwarsa. Pilih ulang file Excel.');
        }

        if (array_diff(array_keys($parsed['reports']), $this->companies->all()->where('is_active', true)->modelKeys())) {
            throw new RuntimeException('Badan usaha sudah berubah. Pilih ulang file Excel.');
        }

        return $parsed;
    }

    public function forget(string $key): void
    {
        Cache::forget($key);
        Cache::forget($key.':status');
    }

    /**
     * Pasangkan berdasarkan kop laporan, terlepas dari urutan tab. Nama tab menjadi
     * cadangan saat kop tidak menyebut badan usaha.
     *
     * @return array{reports: array<int, array<string, mixed>>, warnings: list<string>}
     */
    public function read(string $path, ?int $selectedId): array
    {
        $selected = $selectedId === null ? null : $this->companies->all()->find($selectedId);
        if ($selectedId !== null && ! $selected?->is_active) {
            throw new RuntimeException('Pilih badan usaha yang aktif.');
        }

        $strings = $this->reader->sharedStrings($path);
        $sheets = $this->reader->sheets($path);
        $groups = [];
        $warnings = [];
        $detected = [];

        foreach ($sheets as $name => $sheet) {
            $info = $this->identify($path, $sheet, (string) $name, $strings);
            if ($info !== null) {
                $detected[$name] = $info;
            }
        }

        if (! in_array('stock', array_column($detected, 'type'), true)) {
            if ($detected !== []) {
                throw new RuntimeException('Ada laporan penjualan, tetapi tidak ada laporan stok ERP.');
            }
            if ($selected === null) {
                throw new RuntimeException('Pilih Badan Usaha untuk file DOS atau periksa format laporan stok.');
            }

            return ['reports' => [], 'warnings' => []];
        }

        foreach ($detected as $name => $info) {
            $company = $info['company'] ?? (count($detected) === 1 ? $selected : null);
            if (! $company?->is_active) {
                $warnings[] = "Tab {$name} dilewati. Periksa nama dan alias di Master Badan Usaha.";

                continue;
            }
            if ($selectedId !== null && $company->id !== $selectedId) {
                continue;
            }

            $groups[$company->id][$info['type']][] = (string) $name;
        }

        $reports = [];
        foreach ($groups as $id => $tabs) {
            if (empty($tabs['stock'])) {
                $warnings[] = 'Tidak ada stok untuk tab '.$tabs['sales'][0].'.';

                continue;
            }

            $report = $this->stocks->readSheet($path, $sheets[$tabs['stock'][0]], $strings);
            if (count($tabs['stock']) > 1 || count($tabs['sales'] ?? []) > 1) {
                $report['issue'] = 'Ada beberapa tab stok atau penjualan untuk satu badan usaha. Sisakan satu per jenis.';
            } elseif (isset($tabs['sales'][0])) {
                $name = $tabs['sales'][0];
                try {
                    $sales = $this->sales->allocationSales($path, $sheets[$name], $strings);
                    if ($sales['items'] !== []) {
                        $report['sales'] = $sales + ['sheet' => $name];
                    }
                } catch (UnexpectedValueException $exception) {
                    $report['issue'] = $exception->getMessage();
                }
            }

            $reports[$id] = $report;
        }

        if ($reports === []) {
            throw new RuntimeException(implode(' ', $warnings) ?: 'Badan usaha yang dipilih tidak cocok dengan laporan stok.');
        }

        return compact('reports', 'warnings');
    }

    /**
     * @param  array<int, string>  $strings
     * @return array{type: string, company: ?BadanUsaha}|null
     */
    private function identify(string $path, string $sheet, string $name, array $strings): ?array
    {
        $company = null;
        foreach ($this->reader->iterateRows($path, $sheet, $strings) as $cells) {
            $type = match (true) {
                $this->stocks->headerMap($cells) !== null => 'stock',
                $this->sales->isAllocationSalesHeader($cells) => 'sales',
                default => null,
            };
            if ($type !== null) {
                $label = preg_replace('/^(?:stock|stok|penjualan|penj|sales)[\s._-]+/i', '', $name);
                $tabCompany = $this->companies->resolve($label);
                if ($company && $tabCompany && $tabCompany->id !== $company->id) {
                    throw new RuntimeException("Nama tab {$name} tidak cocok dengan badan usaha di kop laporan.");
                }

                return ['type' => $type, 'company' => $company ?? $tabCompany];
            }

            $company ??= $this->companies->resolve($cells['A'] ?? null);
            if ((int) ($cells['_row'] ?? 0) >= 20) {
                break;
            }
        }

        return null;
    }
}
