<?php

namespace App\Services;

use App\Models\BrandDosTarget;
use App\Models\CsaImport;
use App\Models\CsaImportItem;
use App\Models\StockAllocation;
use App\Models\StockAllocationLine;
use App\Models\StockAllocationTransfer;
use App\Models\WarehouseMapping;
use App\Support\ItemName;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Saran alokasi stok antar gudang dari data stok, penjualan & incoming per gudang × SKU. Sumbernya file DOS
 * (tab "Data") atau laporan stok ERP [XRSTOK02] + laporan penjualan yang sudah di-upload.
 *
 * Per SKU: gudang yang stoknya di bawah target DOS menerima dari gudang satu region yang stoknya di atas target,
 * lalu dari gudang PUSAT. PUSAT terhubung ke semua region: mengirim ke depo mana pun dan menerima dari depo mana pun.
 * Gudang pengirim tetap menyisakan stok fisik sebesar target DOS.
 * Gudang paling kritis dilayani lebih dulu, diambil dari gudang yang paling berlebih. Kekurangan yang tidak
 * tertutup transfer menjadi rekomendasi PO.
 */
class StockAllocationService
{
    /**
     * Region yang tidak ikut dialokasikan: gudang retur dan gudang non-penjualan (aktiva, dll.).
     */
    public const EXCLUDED_REGIONS = ['RETUR', 'OTHER'];

    /**
     * Gudang pusat: mengirim ke dan menerima dari depo di region mana pun.
     */
    public const HUB_REGION = 'PUSAT';

    /**
     * Gudang transit di laporan stok ERP (#HPMBDG = barang dalam perjalanan ke GMBDG).
     */
    public const TRANSIT_PREFIX = '#HPM';

    /**
     * Header kolom yang dikenali (nama kolom di file → field).
     *
     * @var array<string, list<string>>
     */
    private const HEADERS = [
        'warehouse' => ['GUDANG', 'KODE GUDANG', 'WAREHOUSE'],
        'region' => ['REGION', 'WILAYAH'],
        'brand' => ['BRAND'],
        'type' => ['TYPE', 'TIPE'],
        'color' => ['WARNA', 'COLOR'],
        'description' => ['KETERANGAN'],
        'qty' => ['QTY', 'JUMLAH'],
        'sku' => ['KODE SKU', 'SKU', 'KODE BARANG'],
        'name' => ['NAMA BARANG', 'NAMA PRODUK'],
    ];

    private const REQUIRED = ['warehouse', 'description', 'qty', 'sku'];

    public function __construct(
        private XlsxReader $reader,
        private StockReportReader $stockReport,
    ) {}

    public function import(string $path, string $name, ?string $fileName, int $targetDos, int $minTransferQty, ?int $userId, bool $useBrandTargets = true, ?int $badanUsahaId = null): StockAllocation
    {
        $report = $this->stockReport->read($path);
        [$rows, $sources] = $report !== null ? $this->fromStockReport($report, $badanUsahaId) : [$this->read($path), []];

        return DB::transaction(function () use ($rows, $sources, $name, $fileName, $targetDos, $minTransferQty, $userId, $useBrandTargets, $badanUsahaId): StockAllocation {
            $allocation = StockAllocation::create([
                'name' => $name,
                'badan_usaha_id' => $badanUsahaId,
                'file_name' => $fileName,
                'target_dos' => $targetDos,
                'use_brand_targets' => $useBrandTargets,
                'min_transfer_qty' => $minTransferQty,
                'created_by' => $userId,
            ] + $sources);

            $now = now();
            foreach (array_chunk($rows, 500) as $chunk) {
                StockAllocationLine::insert(array_map(fn (array $row): array => $row + [
                    'stock_allocation_id' => $allocation->id,
                    'status' => 'healthy',
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $chunk));
            }

            $this->allocate($allocation);

            return $allocation->refresh();
        });
    }

    /**
     * Baca file stok: satu baris per gudang × SKU × keterangan (STOCK, ST 30 HARI, INCOMING).
     *
     * @return list<array{region: string, warehouse: string, sku: string, product_name: string, stock: int, incoming: int, sales_qty: int, sales_days: int}>
     */
    public function read(string $path): array
    {
        $strings = $this->reader->sharedStrings($path);
        $sheets = $this->reader->sheets($path);

        // File DOS menyimpan data mentahnya di tab "Data"; file lain cukup tab pertama yang header-nya cocok
        uksort($sheets, fn (string $a, string $b): int => (strcasecmp($b, 'Data') === 0) <=> (strcasecmp($a, 'Data') === 0));

        foreach ($sheets as $sheetPath) {
            $columns = null;
            $items = [];

            foreach ($this->reader->iterateRows($path, $sheetPath, $strings) as $row) {
                $rowNumber = (int) ($row['_row'] ?? 0);
                unset($row['_row']);

                if ($columns === null) {
                    $columns = $this->detectColumns($row);

                    if ($columns === null && $rowNumber >= 10) {
                        break;
                    }

                    continue;
                }

                $this->collect($items, $row, $columns);
            }

            if ($columns !== null) {
                return $this->finish($items);
            }
        }

        throw new RuntimeException('Kolom GUDANG, KETERANGAN, QTY dan KODE_SKU tidak ditemukan. Gunakan format tab "Data" di file DOS.');
    }

    /**
     * Hitung ulang status & saran transfer dari data stok yang tersimpan (saran lama, termasuk yang disetujui, diganti).
     */
    public function allocate(StockAllocation $allocation): void
    {
        DB::transaction(function () use ($allocation): void {
            $allocation->transfers()->delete();

            $defaultTarget = $allocation->target_dos;
            $useBrandTargets = (bool) ($allocation->use_brand_targets ?? true);
            $brandTargets = $useBrandTargets
                ? BrandDosTarget::query()->where('is_active', true)->whereNotNull('target_dos')->get()
                : collect();
            $min = max(1, $allocation->min_transfer_qty);
            $lines = $allocation->lines()->get();
            $this->fillMissingBrands($allocation, $lines);

            foreach ($lines as $line) {
                $lineTarget = $useBrandTargets
                    ? BrandDosTarget::resolveFromCollection($brandTargets, $line->brand, $line->warehouse, $line->region, $defaultTarget)
                    : $defaultTarget;

                $line->target_dos = $lineTarget;
                $line->avg_daily_sales = round($this->daily($line), 2);
                $line->dos_before = $this->dos($line, $line->stock);
                $line->need_qty = max(0, (int) ceil(round($this->ideal($line, $lineTarget) - $line->stock - $line->incoming, 6)));
                $line->status = $this->status($line->dos_before, $lineTarget, $line->need_qty);
            }

            $transfers = [];
            $now = now();

            foreach ($lines->groupBy('sku') as $group) {
                $surplus = [];
                foreach ($group as $line) {
                    $qty = $this->surplus($line, $line->effectiveTargetDos($defaultTarget));
                    if ($qty >= $min) {
                        $surplus[$line->id] = $qty;
                    }
                }

                if ($surplus === []) {
                    continue;
                }

                // Gudang paling kritis (DOS terkecil, lalu yang paling laku) menerima lebih dulu
                $receivers = $group->filter(fn (StockAllocationLine $line): bool => $line->need_qty >= $min)
                    ->sortBy([['dos_before', 'asc'], ['avg_daily_sales', 'desc']]);
                // Diambil dari gudang paling berlebih: yang tidak ada penjualan dulu, lalu DOS terbesar
                $sources = $group->filter(fn (StockAllocationLine $line): bool => isset($surplus[$line->id]))
                    ->sortByDesc(fn (StockAllocationLine $line): float => $line->dos_before ?? PHP_FLOAT_MAX);

                foreach ($receivers as $to) {
                    $remaining = $to->need_qty;
                    // Pusat menerima dari depo mana pun; depo dari depo satu region dulu (lebih dekat), baru pusat
                    $candidates = $this->isHub($to)
                        ? $sources->reject(fn (StockAllocationLine $from): bool => $this->isHub($from))
                        : $sources->filter(fn (StockAllocationLine $from): bool => $from->region === $to->region)
                            ->concat($sources->filter(fn (StockAllocationLine $from): bool => $this->isHub($from)));

                    foreach ($candidates as $from) {
                        $qty = min($remaining, $surplus[$from->id]);
                        if ($qty < $min) {
                            continue;
                        }

                        $transfers[] = [
                            'stock_allocation_id' => $allocation->id,
                            'from_line_id' => $from->id,
                            'to_line_id' => $to->id,
                            'region' => $to->region,
                            'sku' => $to->sku,
                            'product_name' => $to->product_name,
                            'from_warehouse' => $from->warehouse,
                            'to_warehouse' => $to->warehouse,
                            'suggested_qty' => $qty,
                            'qty' => $qty,
                            'status' => StockAllocationTransfer::STATUS_PENDING,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];

                        $surplus[$from->id] -= $qty;
                        $remaining -= $qty;

                        if ($remaining < $min) {
                            break;
                        }
                    }
                }
            }

            foreach (array_chunk($transfers, 500) as $chunk) {
                StockAllocationTransfer::insert($chunk);
            }

            $this->refreshTotals($allocation, $lines);
        });
    }

    /**
     * Hitung ulang stok & DOS sesudah transfer, sisa PO, dan ringkasan (saran yang ditolak tidak dihitung).
     *
     * @param  Collection<int, StockAllocationLine>|null  $lines
     */
    public function refreshTotals(StockAllocation $allocation, ?Collection $lines = null): void
    {
        $lines ??= $allocation->lines()->get();
        $active = $allocation->transfers()
            ->where('status', '!=', StockAllocationTransfer::STATUS_REJECTED)
            ->get(['from_line_id', 'to_line_id', 'qty']);
        $in = $active->groupBy('to_line_id')->map(fn (Collection $rows): int => (int) $rows->sum('qty'));
        $out = $active->groupBy('from_line_id')->map(fn (Collection $rows): int => (int) $rows->sum('qty'));

        $changed = [];
        foreach ($lines as $line) {
            $line->transfer_in = $in[$line->id] ?? 0;
            $line->transfer_out = $out[$line->id] ?? 0;
            $line->dos_after = $this->dos($line, $line->stockAfter());
            $lineTarget = $line->effectiveTargetDos($allocation->target_dos);
            $line->po_qty = max(0, (int) ceil(round($this->ideal($line, $lineTarget) - $line->stockAfter() - $line->incoming, 6)));

            if ($line->isDirty()) {
                $changed[] = $line;
            }
        }

        $this->saveLines($changed);

        $allocation->update([
            'warehouse_count' => $lines->pluck('warehouse')->unique()->count(),
            'sku_count' => $lines->pluck('sku')->unique()->count(),
            'transfer_count' => $active->count(),
            'transfer_qty' => (int) $active->sum('qty'),
            'po_qty_before' => (int) $lines->sum('need_qty'),
            'po_qty_after' => (int) $lines->sum('po_qty'),
        ]);
    }

    /**
     * @param  iterable<StockAllocationTransfer>  $transfers
     */
    public function decide(StockAllocation $allocation, iterable $transfers, string $status, ?int $userId): void
    {
        DB::transaction(function () use ($allocation, $transfers, $status, $userId): void {
            foreach ($transfers as $transfer) {
                // Yang sudah masuk dokumen mutasi tidak berubah lagi
                if ($transfer->isLocked()) {
                    continue;
                }

                // Saran yang ditolak dipakai lagi: stoknya mungkin sudah terpakai saran lain dari gudang yang sama
                if ($transfer->status === StockAllocationTransfer::STATUS_REJECTED && $status !== StockAllocationTransfer::STATUS_REJECTED) {
                    $this->ensureAvailable($transfer, $transfer->qty);
                }

                $transfer->update([
                    'status' => $status,
                    'decided_by' => $status === StockAllocationTransfer::STATUS_PENDING ? null : $userId,
                    'decided_at' => $status === StockAllocationTransfer::STATUS_PENDING ? null : now(),
                ]);
            }

            $this->refreshTotals($allocation);
        });
    }

    public function changeQty(StockAllocationTransfer $transfer, int $qty, ?int $userId): void
    {
        if ($transfer->isLocked()) {
            throw new RuntimeException('Saran ini sudah masuk dokumen mutasi.');
        }

        DB::transaction(function () use ($transfer, $qty, $userId): void {
            $this->ensureAvailable($transfer, $qty);

            $transfer->update([
                'qty' => $qty,
                'status' => StockAllocationTransfer::STATUS_APPROVED,
                'decided_by' => $userId,
                'decided_at' => now(),
            ]);

            $this->refreshTotals($transfer->allocation);
        });
    }

    /**
     * Stok gudang pengirim untuk produk ini yang belum dipakai saran lain (yang tidak ditolak) dari gudang yang sama.
     */
    public function availableQty(StockAllocationTransfer $transfer): int
    {
        $usedByOthers = (int) StockAllocationTransfer::query()
            ->where('from_line_id', $transfer->from_line_id)
            ->whereKeyNot($transfer->getKey())
            ->where('status', '!=', StockAllocationTransfer::STATUS_REJECTED)
            ->sum('qty');

        return max(0, (int) $transfer->fromLine->stock - $usedByOthers);
    }

    private function ensureAvailable(StockAllocationTransfer $transfer, int $qty): void
    {
        $available = $this->availableQty($transfer);

        if ($qty > $available) {
            throw new RuntimeException("Stok {$transfer->from_warehouse} untuk {$transfer->product_name} tinggal {$available} unit; sisanya sudah dipakai saran lain.");
        }
    }

    /**
     * @param  array<string, string>  $row
     * @return array<string, string>|null
     */
    private function detectColumns(array $row): ?array
    {
        $columns = [];
        foreach ($row as $column => $value) {
            $header = trim((string) preg_replace('/[\s_]+/', ' ', strtoupper($value)));
            foreach (self::HEADERS as $field => $names) {
                if (! isset($columns[$field]) && in_array($header, $names, true)) {
                    $columns[$field] = $column;
                }
            }
        }

        foreach (self::REQUIRED as $field) {
            if (! isset($columns[$field])) {
                return null;
            }
        }

        return $columns;
    }

    /**
     * @param  array<string, array<string, mixed>>  $items
     * @param  array<string, string>  $row
     * @param  array<string, string>  $columns
     */
    private function collect(array &$items, array $row, array $columns): void
    {
        $value = fn (string $field): string => trim((string) preg_replace('/\s+/', ' ', $row[$columns[$field] ?? ''] ?? ''));

        $warehouse = $value('warehouse');
        $sku = $value('sku');
        if ($warehouse === '' || $sku === '') {
            return;
        }

        $region = strtoupper($value('region')) ?: 'SEMUA';
        $key = $region.'|'.$warehouse.'|'.$sku;
        $qty = (int) round((float) str_replace(',', '.', $value('qty')));

        $brand = BrandDosTarget::normalizeBrand($value('brand')) ?: null;

        $items[$key] ??= [
            'region' => $region,
            'warehouse' => $warehouse,
            'sku' => $sku,
            'brand' => $brand,
            'product_name' => $value('name') ?: (trim($value('brand').' '.$value('type').' '.$value('color')) ?: $sku),
            'stock' => 0,
            'incoming' => 0,
            'sales' => [],
        ];

        if ($items[$key]['brand'] === null && $brand !== null) {
            $items[$key]['brand'] = $brand;
        }

        $description = strtoupper($value('description'));

        if (str_contains($description, 'INCOMING') || str_contains($description, 'OTW')) {
            $items[$key]['incoming'] += $qty;
        } elseif (preg_match('/\b(?:ST|SALES|PENJUALAN)\b\D*?(\d+)\s*HARI/', $description, $match)) {
            $items[$key]['sales'][(int) $match[1]] = ($items[$key]['sales'][(int) $match[1]] ?? 0) + $qty;
        } elseif (str_contains($description, 'STOCK') || str_contains($description, 'STOK')) {
            $items[$key]['stock'] += $qty;
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $items
     * @return list<array{region: string, warehouse: string, sku: string, product_name: string, stock: int, incoming: int, sales_qty: int, sales_days: int}>
     */
    private function finish(array $items): array
    {
        $rows = [];
        foreach ($items as $item) {
            if (in_array($item['region'], self::EXCLUDED_REGIONS, true)) {
                continue;
            }

            // Penjualan 30 hari dipakai kalau ada (sama dengan status DOS 30D di file), selain itu periode terpanjang
            $days = isset($item['sales'][30]) ? 30 : ($item['sales'] === [] ? 30 : max(array_keys($item['sales'])));
            $sales = max(0, (int) ($item['sales'][$days] ?? 0));
            $stock = max(0, $item['stock']);
            $incoming = max(0, $item['incoming']);

            if ($stock === 0 && $incoming === 0 && $sales === 0) {
                continue;
            }

            $rows[] = [
                'region' => $item['region'],
                'warehouse' => $item['warehouse'],
                'sku' => $item['sku'],
                'brand' => $item['brand'] ?? null,
                'product_name' => mb_substr($item['product_name'], 0, 255),
                'stock' => $stock,
                'incoming' => $incoming,
                'sales_qty' => $sales,
                'sales_days' => max(1, $days),
            ];
        }

        return $rows;
    }

    private function daily(StockAllocationLine $line): float
    {
        return $line->sales_qty / max(1, $line->sales_days);
    }

    private function ideal(StockAllocationLine $line, int $target): float
    {
        return $target * $this->daily($line);
    }

    private function dos(StockAllocationLine $line, int $stock): ?float
    {
        $daily = $this->daily($line);

        return $daily > 0 ? round($stock / $daily, 1) : null;
    }

    /**
     * Stok yang boleh dipindah: stok fisik di atas target DOS. Incoming tidak dihitung supaya gudang pengirim
     * tidak kosong kalau barang yang sedang di jalan terlambat datang.
     */
    private function surplus(StockAllocationLine $line, int $target): int
    {
        if ($line->stock <= 0) {
            return 0;
        }

        return max(0, (int) floor(round($line->stock - $this->ideal($line, $target), 6)));
    }

    private function isHub(StockAllocationLine $line): bool
    {
        return $line->region === self::HUB_REGION;
    }

    /**
     * Baris alokasi dari laporan stok ERP + laku dari laporan penjualan yang sudah di-upload (Laporan Penjualan CSA).
     * Hanya HP & tablet di gudang yang punya region di Pemetaan Gudang; stok gudang transit #HPMxxx menjadi
     * incoming depo GMxxx.
     *
     * @param  array{stock_date: ?string, rows: list<array<string, mixed>>}  $report
     * @return array{0: list<array<string, mixed>>, 1: array<string, mixed>} [baris, sumber data alokasi]
     */
    private function fromStockReport(array $report, ?int $badanUsahaId = null): array
    {
        $regions = WarehouseMapping::query()
            ->where('is_active', true)
            ->whereNotNull('region')
            ->where('region', '!=', '')
            ->pluck('region', 'csa_code')
            ->mapWithKeys(fn (string $region, string $code): array => [strtoupper(trim($code)) => strtoupper(trim($region))]);

        if ($regions->isEmpty()) {
            throw new RuntimeException('Belum ada gudang yang punya region. Isi kolom Region di menu Pemetaan Gudang.');
        }

        $sales = $this->salesImportFor($report['stock_date'], $badanUsahaId);

        if ($sales === null) {
            throw new RuntimeException('Belum ada laporan penjualan untuk menghitung laku. Upload dulu di Laporan Penjualan CSA.');
        }

        $days = $sales->periodDays() ?? 30;
        $items = [];
        $line = function (string $warehouse, string $sku, string $name, ?string $brand) use (&$items, $regions, $days): string {
            $key = $warehouse.'|'.$sku;
            $normalizedBrand = BrandDosTarget::normalizeBrand($brand) ?: null;

            $items[$key] ??= [
                'region' => $regions[$warehouse],
                'warehouse' => $warehouse,
                'sku' => $sku,
                'brand' => $normalizedBrand,
                'product_name' => mb_substr(ItemName::label($name, $brand), 0, 255),
                'stock' => 0,
                'incoming' => 0,
                'sales_qty' => 0,
                'sales_days' => $days,
            ];

            if ($items[$key]['brand'] === null && $normalizedBrand !== null) {
                $items[$key]['brand'] = $normalizedBrand;
            }

            return $key;
        };

        $salesItems = $sales->items()->where('is_unit', true)->where('qty', '>', 0)->get();
        $salesUnitSkus = array_fill_keys($salesItems->pluck('kode_barang')->all(), true);

        foreach ($report['rows'] as $row) {
            $isUnit = ItemName::describe($row['name'], $row['sort_code'])[2] || isset($salesUnitSkus[$row['sku']]);

            if ($row['qty'] <= 0 || ! $isUnit) {
                continue;
            }

            $isTransit = str_starts_with($row['warehouse'], self::TRANSIT_PREFIX);
            $warehouse = $isTransit ? 'GM'.substr($row['warehouse'], strlen(self::TRANSIT_PREFIX)) : $row['warehouse'];

            if (! isset($regions[$warehouse])) {
                continue;
            }

            $key = $line($warehouse, $row['sku'], $row['name'], $row['brand']);
            $items[$key][$isTransit ? 'incoming' : 'stock'] += $row['qty'];
        }

        foreach ($salesItems as $item) {
            $warehouse = strtoupper($item->kode_gudang);

            if (isset($regions[$warehouse])) {
                $key = $line($warehouse, $item->kode_barang, $item->nama_barang, $item->brand);
                $items[$key]['sales_qty'] += $item->qty;
            }
        }

        $rows = array_values(array_filter($items, fn (array $item): bool => ! in_array($item['region'], self::EXCLUDED_REGIONS, true)));

        return [$rows, [
            'stock_date' => $report['stock_date'] ?? now()->toDateString(),
            'sales_import_id' => $sales->id,
            'sales_start' => $sales->period_start,
            'sales_end' => $sales->period_end,
        ]];
    }

    /**
     * Laporan penjualan terbaru yang periodenya berakhir sebelum/pada tanggal stok (kalau tidak ada, yang terbaru).
     * Jika badan usaha dipilih, prioritaskan laporan penjualan milik badan usaha tersebut.
     */
    private function salesImportFor(?string $stockDate, ?int $badanUsahaId = null): ?CsaImport
    {
        $baseQuery = fn (bool $filterCompany = false) => CsaImport::query()
            ->where('status', 'completed')
            ->where('report_type', CsaImport::REPORT_SALES)
            ->whereHas('items', fn ($items) => $items->where('is_unit', true))
            ->when(
                $filterCompany && $badanUsahaId !== null,
                fn ($query) => $query->whereHas('shipments', fn ($shipments) => $shipments->where('badan_usaha_id', $badanUsahaId)),
            )
            ->orderByDesc('period_end')
            ->orderByDesc('id');

        if ($badanUsahaId !== null) {
            $forCompany = ($stockDate !== null ? $baseQuery(true)->whereDate('period_end', '<=', $stockDate)->first() : null)
                ?? $baseQuery(true)->first();

            if ($forCompany !== null) {
                return $forCompany;
            }
        }

        return ($stockDate !== null ? $baseQuery()->whereDate('period_end', '<=', $stockDate)->first() : null) ?? $baseQuery()->first();
    }

    /**
     * Lengkapi brand untuk baris alokasi lama (sebelum kolom brand disimpan) saat dihitung ulang.
     *
     * @param  Collection<int, StockAllocationLine>  $lines
     */
    private function fillMissingBrands(StockAllocation $allocation, Collection $lines): void
    {
        $missing = $lines->filter(fn (StockAllocationLine $line): bool => blank($line->brand));

        if ($missing->isEmpty()) {
            return;
        }

        $salesBrands = $allocation->sales_import_id !== null
            ? CsaImportItem::query()
                ->where('csa_import_id', $allocation->sales_import_id)
                ->whereNotNull('brand')
                ->where('brand', '!=', '')
                ->pluck('brand', 'kode_barang')
            : collect();

        foreach ($missing as $line) {
            $fromSales = $salesBrands->get($line->sku);
            $fromName = explode(' ', trim((string) $line->product_name))[0] ?? '';
            $brand = BrandDosTarget::normalizeBrand($fromSales ?: $fromName);

            if ($brand !== '') {
                $line->brand = $brand;
            }
        }
    }

    private function status(?float $dos, int $target, int $needQty = 0): string
    {
        return StockAllocationLine::classifyStatus($dos, $target, $needQty);
    }

    /**
     * @param  list<StockAllocationLine>  $lines
     */
    private function saveLines(array $lines): void
    {
        $columns = ['id', 'stock_allocation_id', 'region', 'warehouse', 'sku', 'brand', 'product_name', 'stock', 'incoming',
            'sales_qty', 'sales_days', 'target_dos', 'avg_daily_sales', 'dos_before', 'dos_after', 'status', 'need_qty',
            'transfer_in', 'transfer_out', 'po_qty'];
        $now = now();

        foreach (array_chunk($lines, 500) as $chunk) {
            StockAllocationLine::upsert(
                array_map(fn (StockAllocationLine $line): array => $line->only($columns) + [
                    'created_at' => $line->created_at ?? $now,
                    'updated_at' => $now,
                ], $chunk),
                ['id'],
                array_values(array_diff([...$columns, 'updated_at'], ['id', 'stock_allocation_id'])),
            );

            foreach ($chunk as $line) {
                $line->syncOriginal();
            }
        }
    }
}
