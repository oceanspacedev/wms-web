<?php

namespace App\Services;

use App\Models\CsaImport;
use App\Models\WarehouseMapping;
use App\Support\ItemName;
use DateTimeImmutable;
use Exception;
use Illuminate\Support\Facades\DB;
use UnexpectedValueException;

class CsaExcelParserService
{
    /**
     * Nama gudang per kode untuk laporan tanpa kolom "Gudang"; dimuat sekali per file.
     *
     * @var array<string, string>|null
     */
    private ?array $warehouseNames = null;

    public function __construct(
        private XlsxReader $reader,
        private TransferOrderReportParser $transferOrders,
        private BadanUsahaResolver $badanUsahaResolver,
    ) {}

    /**
     * Parse a CSA sales report, a transfer order (TO) report or a depot shipment workbook into shipments.
     *
     * @return array{
     *     report_type: string,
     *     total_raw_rows: int,
     *     total_shipments: int,
     *     by_sheet: array<string, array{total_sj: int, total_qty: int, total_nominal: float}>,
     *     shipments: array<int, array<string, mixed>>,
     *     items?: list<array<string, mixed>>,
     *     period?: array{0: ?string, 1: ?string}
     * }
     */
    public function parseAndAggregate(string $filePath): array
    {
        if (! file_exists($filePath)) {
            throw new Exception("File not found: {$filePath}");
        }

        $sharedStrings = $this->reader->sharedStrings($filePath);
        $sheets = $this->reader->sheets($filePath);

        $salesSheet = null;
        $transferSheet = null;
        $depotSheets = [];

        foreach ($sheets as $sheetName => $sheetPath) {
            $kind = $this->classifySheet($filePath, $sheetPath, $sharedStrings);

            if ($kind === 'sales' && $salesSheet === null) {
                $salesSheet = $sheetPath;
            }

            if ($kind === 'transfer' && $transferSheet === null) {
                $transferSheet = $sheetPath;
            }

            if ($kind === 'depot') {
                $depotSheets[$sheetName] = $sheetPath;
            }
        }

        if ($salesSheet !== null) {
            return ['report_type' => CsaImport::REPORT_SALES] + $this->parseSalesSheet($filePath, $salesSheet, $sharedStrings);
        }

        if ($transferSheet !== null) {
            return ['report_type' => CsaImport::REPORT_TRANSFER] + $this->transferOrders->parse($filePath, $transferSheet, $sharedStrings);
        }

        if ($depotSheets !== []) {
            return ['report_type' => CsaImport::REPORT_SALES] + $this->parseDepotSheets($filePath, $depotSheets, $sharedStrings);
        }

        throw new Exception('Format Excel tidak dikenali sebagai laporan penjualan CSA, laporan realisasi TO, atau laporan pengiriman depo');
    }

    /**
     * @param  array<int, string>  $sharedStrings
     */
    protected function classifySheet(string $filePath, string $sheetPath, array $sharedStrings): string
    {
        $seen = 0;

        foreach ($this->reader->iterateRows($filePath, $sheetPath, $sharedStrings) as $cells) {
            $seen++;
            $text = strtolower(implode(' ', $cells));

            if ($this->transferOrders->isTitleRow($cells)) {
                return 'transfer';
            }

            if (str_contains($text, 'nama barang') && str_contains($text, 'nomor sj')) {
                return 'sales';
            }

            if ((str_contains($text, 'nomor sj') || str_contains($text, 'surat jalan'))
                && (str_contains($text, 'depo') || str_contains($text, 'berat'))) {
                return 'depot';
            }

            if (str_contains($text, 'shipment') && (str_contains($text, 'tariff') || str_contains($text, 'weight') || str_contains($text, 'tarif'))) {
                return 'invoice';
            }

            if ($seen >= 20) {
                break;
            }
        }

        return 'unknown';
    }

    /**
     * @param  array<int, string>  $sharedStrings
     * @return array{
     *     total_raw_rows: int,
     *     total_shipments: int,
     *     by_sheet: array<string, array{total_sj: int, total_qty: int, total_nominal: float}>,
     *     shipments: array<int, array<string, mixed>>,
     *     items: list<array<string, mixed>>,
     *     period: array{0: ?string, 1: ?string}
     * }
     */
    protected function parseSalesSheet(string $filePath, string $sheetPath, array $sharedStrings): array
    {
        $warehouseMappings = WarehouseMapping::query()
            ->where('is_active', true)
            ->pluck('target_sheet', 'csa_code')
            ->toArray();

        $this->warehouseNames = null;
        $headerMap = [];
        $badanUsaha = 'PT. MEDIA SELULAR INDONESIA';
        $badanUsahaDetected = false;
        $period = [null, null];
        $rawRowCount = 0;
        $groupedShipments = [];
        $items = [];

        foreach ($this->reader->iterateRows($filePath, $sheetPath, $sharedStrings) as $cells) {
            $rowNumber = (int) ($cells['_row'] ?? 0);

            if ($headerMap === []) {
                if ($this->isSalesHeader($cells)) {
                    $headerMap = $this->buildHeaderMap($cells);

                    continue;
                }

                $title = trim($cells['A'] ?? '');
                if (! $badanUsahaDetected && $rowNumber < 8 && $title !== '') {
                    $resolved = $this->badanUsahaResolver->resolve($title);

                    if ($resolved !== null) {
                        $badanUsaha = $resolved->nama;
                        $badanUsahaDetected = true;
                    } elseif (preg_match('/\b(PT|CV)\b/i', $title) === 1) {
                        $badanUsaha = $title;
                        $badanUsahaDetected = true;
                    }
                }

                $period = $this->salesPeriod($title) ?? $period;

                continue;
            }

            $rawRowCount++;
            $this->accumulateSalesRow($cells, $headerMap, $groupedShipments, $warehouseMappings, $badanUsaha);
            $this->accumulateSalesItem($cells, $headerMap, $items, $badanUsaha);
        }

        if ($headerMap === []) {
            throw new Exception('Header laporan penjualan CSA tidak ditemukan');
        }

        return $this->finalize($groupedShipments, $rawRowCount) + ['items' => array_values($items), 'period' => $period];
    }

    /**
     * @return array{string, string}|null
     */
    private function salesPeriod(string $title): ?array
    {
        if (preg_match('/^Tanggal\s*:\s*([^\s]+)\s+(?:sd|s\/d|-)\s+([^\s]+)/i', $title, $match) !== 1) {
            return null;
        }

        $start = $this->parsePeriodDate($match[1]);
        $end = $this->parsePeriodDate($match[2]);

        return $start && $end ? [$start, $end] : null;
    }

    /**
     * Hanya rekap barang, tanpa membuat pengiriman atau mengubah riwayat impor CSA.
     *
     * @param  array<int, string>  $strings
     * @return array{items: list<array<string, mixed>>, period: array{?string, ?string}}
     */
    public function allocationSales(string $path, string $sheet, array $strings): array
    {
        $items = [];
        $period = [null, null];
        $map = null;

        foreach ($this->reader->iterateRows($path, $sheet, $strings) as $cells) {
            if ($map === null) {
                if ($this->isAllocationSalesHeader($cells)) {
                    $map = $this->buildHeaderMap($cells, itemsOnly: true);
                } else {
                    $period = $this->salesPeriod(trim($cells['A'] ?? '')) ?? $period;
                }

                continue;
            }

            if (is_numeric($this->cell($cells, $map, 'qty')) && $this->cell($cells, $map, 'kode_barang') !== '') {
                $this->accumulateSalesItem($cells, $map, $items, itemsOnly: true);
            }
        }

        return ['items' => array_values($items), 'period' => $period];
    }

    protected function parsePeriodDate(string $value): ?string
    {
        foreach (['!d/m/Y', '!j-M-y', '!j-M-Y'] as $format) {
            $date = DateTimeImmutable::createFromFormat($format, $value);

            if ($date !== false) {
                return $date->format('Y-m-d');
            }
        }

        return null;
    }

    /**
     * @param  array<string, string>  $depotSheets
     * @param  array<int, string>  $sharedStrings
     * @return array{
     *     total_raw_rows: int,
     *     total_shipments: int,
     *     by_sheet: array<string, array{total_sj: int, total_qty: int, total_nominal: float}>,
     *     shipments: array<int, array<string, mixed>>
     * }
     */
    protected function parseDepotSheets(string $filePath, array $depotSheets, array $sharedStrings): array
    {
        $rawRowCount = 0;
        $groupedShipments = [];

        foreach ($depotSheets as $sheetName => $sheetPath) {
            $headerMap = [];

            foreach ($this->reader->iterateRows($filePath, $sheetPath, $sharedStrings) as $cells) {
                if ($headerMap === []) {
                    if ($this->rowLooksLikeDepotHeader($cells)) {
                        $headerMap = $this->buildDepotHeaderMap($cells);
                    }

                    continue;
                }

                $rawRowCount++;
                $this->accumulateDepotRow($cells, $headerMap, $groupedShipments, $sheetName);
            }
        }

        return $this->finalize($groupedShipments, $rawRowCount);
    }

    /**
     * @param  array<string, array<string, mixed>>  $groupedShipments
     * @return array{
     *     total_raw_rows: int,
     *     total_shipments: int,
     *     by_sheet: array<string, array{total_sj: int, total_qty: int, total_nominal: float}>,
     *     shipments: array<int, array<string, mixed>>
     * }
     */
    protected function finalize(array $groupedShipments, int $rawRowCount): array
    {
        $shipmentsList = [];
        $bySheet = [];

        foreach ($groupedShipments as $shipment) {
            unset($shipment['items_count']);
            $sheet = $shipment['target_sheet'];

            if (! isset($bySheet[$sheet])) {
                $bySheet[$sheet] = [
                    'total_sj' => 0,
                    'total_qty' => 0,
                    'total_nominal' => 0.0,
                ];
            }

            $bySheet[$sheet]['total_sj']++;
            $bySheet[$sheet]['total_qty'] += $shipment['qty_unit'];
            $bySheet[$sheet]['total_nominal'] += $shipment['total_nominal_sj'];
            $shipmentsList[] = $shipment;
        }

        return [
            'total_raw_rows' => $rawRowCount,
            'total_shipments' => count($shipmentsList),
            'by_sheet' => $bySheet,
            'shipments' => $shipmentsList,
        ];
    }

    /**
     * @param  array<string, string>  $cells
     */
    public function isAllocationSalesHeader(array $cells): bool
    {
        return $this->isSalesHeader($cells)
            || array_diff(['kode gudang', 'kode barang', 'nama barang', 'qty'], $this->labels($cells)) === [];
    }

    /**
     * @param  array<string, string>  $cells
     */
    protected function isSalesHeader(array $cells): bool
    {
        $text = strtolower(implode(' ', $cells));

        return str_contains($text, 'nomor sj') && str_contains($text, 'nama barang');
    }

    /**
     * @param  array<string, string>  $cells
     */
    protected function rowLooksLikeDepotHeader(array $cells): bool
    {
        $text = strtolower(implode(' ', $cells));

        return (str_contains($text, 'nomor sj') || str_contains($text, 'surat jalan'))
            && (str_contains($text, 'depo') || str_contains($text, 'berat'));
    }

    /**
     * @param  array<string, string>  $headerCells
     * @return array<string, string>
     */
    protected function buildHeaderMap(array $headerCells, bool $itemsOnly = false): array
    {
        $labels = $this->labels($headerCells);
        $gudangColumn = $this->findColumn($labels, ['gudang'], true)
            ?? $this->findColumn($labels, ['nama gudang'], true);
        // Kode gudang = kolom "Kode Gudang" langsung, atau "Kode" tepat sebelum "Gudang".
        // Ekspor terjadwal [XSCHRUN] tidak punya kolom "Gudang"; di sana kode gudang adalah "Kode" tepat sebelum "Bank".
        $kodeGudang = $this->findColumn($labels, ['kode gudang'], true)
            ?? $this->kodeColumnBefore($labels, $gudangColumn ?? $this->findColumn($labels, ['bank'], true));

        $map = [
            'tanggal' => $this->findColumn($labels, ['tanggal'], true)
                ?? $this->findColumn($labels, ['tanggal transaksi'], true),
            'no_trans' => $this->findColumn($labels, ['no trans']),
            'no_so' => $this->findColumn($labels, ['nomor so']),
            'no_faktur' => $this->findColumn($labels, ['no faktur']),
            'no_sj' => $this->findColumn($labels, ['nomor sj']),
            'kode_gudang' => $kodeGudang,
            'nama_gudang' => $gudangColumn,
            'customer' => $this->findColumn($labels, ['customer'], true)
                ?? $this->findColumn($labels, ['nama customer'], true),
            'resi' => $this->findColumn($labels, ['nomor resi', 'resi']),
            'memo_header' => $this->findColumn($labels, ['memo header'], true),
            'reff_note' => $this->findColumn($labels, ['ref.note', 'ref note', 'reffnote']),
            'kode_barang' => $this->findColumn($labels, ['kode barang']),
            'nama_barang' => $this->findColumn($labels, ['nama barang']),
            'kategori' => $this->findColumn($labels, ['sort code']),
            'brand' => $this->findColumn($labels, ['family']) ?? $this->findColumn($labels, ['brand']),
            'qty' => $this->findColumn($labels, ['qty'], true),
            'nominal' => $this->findColumn($labels, ['jumlah'], true),
        ];

        $requiredFields = $itemsOnly
            ? ['kode_gudang', 'kode_barang', 'nama_barang', 'qty']
            : ['no_sj', 'qty', 'nominal', 'customer'];

        foreach ($requiredFields as $required) {
            if ($map[$required] === null) {
                throw new UnexpectedValueException("Kolom {$required} tidak ditemukan pada laporan penjualan CSA");
            }
        }

        if ($map['nama_gudang'] === null && $map['kode_gudang'] === null) {
            throw new Exception('Kolom gudang (nama atau kode) tidak ditemukan pada laporan penjualan CSA');
        }

        return $map;
    }

    /**
     * @param  array<string, string>  $labels
     */
    protected function kodeColumnBefore(array $labels, ?string $anchor): ?string
    {
        if ($anchor === null) {
            return null;
        }

        $anchorIndex = $this->columnIndex($anchor);

        foreach ($labels as $column => $label) {
            if ($label === 'kode' && $this->columnIndex($column) === $anchorIndex - 1) {
                return $column;
            }
        }

        return null;
    }

    /**
     * Nama gudang dari laporan; kalau laporannya hanya memuat kode gudang, dari master gudang atau upload sebelumnya.
     *
     * @param  array<string, string>  $cells
     * @param  array<string, string>  $map
     */
    protected function namaGudang(array $cells, array $map, ?string $badanUsaha = null): string
    {
        if ($map['nama_gudang'] !== null) {
            return $this->cell($cells, $map, 'nama_gudang');
        }

        if ($this->warehouseNames === null) {
            $fromMappings = WarehouseMapping::query()
                ->whereNotNull('csa_name')
                ->pluck('csa_name', 'csa_code')
                ->all();

            $buId = $badanUsaha !== null ? $this->badanUsahaResolver->resolveId($badanUsaha) : null;
            $fromSameCompany = $buId !== null
                ? DB::table('csa_shipments')
                    ->where('badan_usaha_id', $buId)
                    ->whereNotNull('nama_gudang')
                    ->where('nama_gudang', '!=', '')
                    ->pluck('nama_gudang', 'kode_gudang')
                    ->all()
                : [];

            $fromItems = DB::table('csa_import_items')
                ->whereNotNull('nama_gudang')
                ->where('nama_gudang', '!=', '')
                ->pluck('nama_gudang', 'kode_gudang')
                ->all();

            $this->warehouseNames = $fromMappings + $fromSameCompany + $fromItems;
        }

        return trim((string) ($this->warehouseNames[$this->cell($cells, $map, 'kode_gudang')] ?? ''));
    }

    /**
     * Brand dari kolom Family; laporan tanpa kolom itu memakai awalan nama barang ("TECNO - HP 4G - ...").
     *
     * @param  array<string, string>  $cells
     * @param  array<string, string>  $map
     */
    protected function brand(array $cells, array $map): string
    {
        if ($map['brand'] !== null) {
            return $this->cell($cells, $map, 'brand');
        }

        $namaBarang = $this->cell($cells, $map, 'nama_barang');

        return str_contains($namaBarang, ' - ') ? trim(strstr($namaBarang, ' - ', true)) : '';
    }

    /**
     * @param  array<string, string>  $headerCells
     * @return array<string, string>
     */
    protected function buildDepotHeaderMap(array $headerCells): array
    {
        $map = [];

        foreach ($this->labels($headerCells) as $column => $label) {
            $field = match (true) {
                str_contains($label, 'tanggal order') => 'tanggal_order',
                str_contains($label, 'tanggal kirim') => 'tanggal_kirim',
                str_contains($label, 'badan usaha') => 'badan_usaha',
                str_contains($label, 'depo') || str_contains($label, 'warehouse') => 'depo',
                str_contains($label, 'tujuan') || str_contains($label, 'dealer') => 'tujuan_dealer',
                str_contains($label, 'alamat') => 'alamat_kirim',
                str_contains($label, 'nama kota') => 'nama_kota',
                str_contains($label, 'brand') => 'brand',
                str_contains($label, 'nomor sj') || str_contains($label, 'surat jalan') => 'no_sj',
                str_contains($label, 'nominal') || str_contains($label, 'value nota') => 'total_nominal_sj',
                str_contains($label, 'reff') => 'reff_note',
                str_contains($label, 'qty unit') => 'qty_unit',
                str_contains($label, 'koli') => 'qty_koli',
                str_contains($label, 'berat') => 'berat',
                str_contains($label, 'ketentuan') => 'ketentuan_biaya_kirim',
                str_contains($label, 'ekspedisi') || str_contains($label, 'expedisi') => 'nama_ekspedisi',
                str_contains($label, 'resi') || str_contains($label, 'awb') => 'no_resi_awb',
                str_contains($label, 'biaya kirim') => 'biaya_kirim',
                str_contains($label, 'status pembayaran') => 'status_pembayaran',
                str_contains($label, 'status pengiriman') => 'status_pengiriman',
                str_contains($label, 'diterima') => 'tanggal_diterima',
                str_contains($label, 'isi unit') => 'ket_isi_unit',
                default => null,
            };

            if ($field !== null && ! isset($map[$field])) {
                $map[$field] = $column;
            }
        }

        if (! isset($map['no_sj']) && ! isset($map['no_resi_awb'])) {
            throw new Exception('Kolom Nomor SJ atau No Resi tidak ditemukan pada laporan pengiriman depo');
        }

        return $map;
    }

    /**
     * @param  array<string, string>  $cells
     * @param  array<string, string>  $map
     * @param  array<string, array<string, mixed>>  $grouped
     * @param  array<string, string>  $warehouseMappings
     */
    protected function accumulateSalesRow(array $cells, array $map, array &$grouped, array $warehouseMappings, string $badanUsaha): void
    {
        $noSj = $this->reader->normalizeIdentifier($this->cell($cells, $map, 'no_sj'));
        $noTrans = $this->reader->normalizeIdentifier($this->cell($cells, $map, 'no_trans'));
        $noFaktur = $this->reader->normalizeIdentifier($this->cell($cells, $map, 'no_faktur'));
        $key = $noSj !== '' ? $noSj : ($noFaktur !== '' ? $noFaktur : $noTrans);

        if ($key === '') {
            return;
        }

        $kodeGudang = trim($this->cell($cells, $map, 'kode_gudang'));
        $namaGudang = $this->namaGudang($cells, $map, $badanUsaha);
        $targetSheet = $warehouseMappings[$kodeGudang] ?? $this->guessTargetSheet($namaGudang, $kodeGudang);
        $qty = (int) ($this->cell($cells, $map, 'qty') !== '' ? $this->cell($cells, $map, 'qty') : 0);
        $nominal = (float) ($this->cell($cells, $map, 'nominal') !== '' ? $this->cell($cells, $map, 'nominal') : 0);
        $tanggalKirim = $this->excelDateToDateString($this->cell($cells, $map, 'tanggal'));
        $customer = trim($this->cell($cells, $map, 'customer'));
        $brand = $this->brand($cells, $map);
        $reffNote = trim($this->cell($cells, $map, 'reff_note'));
        $namaBarang = trim($this->cell($cells, $map, 'nama_barang'));
        [$namaEkspedisi, $noResiAwb] = $this->resolveEkspedisiAndResi($this->cell($cells, $map, 'resi'));

        if ($namaEkspedisi === null && $noResiAwb === null) {
            [$namaEkspedisi, $noResiAwb] = $this->resolveEkspedisiAndResiFromMemo($this->cell($cells, $map, 'memo_header'));
        }

        if (! isset($grouped[$key])) {
            $grouped[$key] = $this->blankShipment($key, $noSj, [
                'no_trans' => $noTrans !== '' ? $noTrans : null,
                'no_so' => $this->reader->normalizeIdentifier($this->cell($cells, $map, 'no_so')) ?: null,
                'tanggal_order' => $tanggalKirim,
                'tanggal_kirim' => $tanggalKirim,
                'badan_usaha' => $badanUsaha,
                'kode_gudang' => $kodeGudang !== '' ? $kodeGudang : $targetSheet,
                'nama_gudang' => $namaGudang,
                'target_sheet' => $targetSheet,
                'tujuan_dealer' => $customer,
                'brand' => $brand,
                'reff_note' => $reffNote,
                'nama_ekspedisi' => $namaEkspedisi,
                'no_resi_awb' => $noResiAwb,
            ]);
        } else {
            if ($grouped[$key]['nama_ekspedisi'] === null && $namaEkspedisi !== null) {
                $grouped[$key]['nama_ekspedisi'] = $namaEkspedisi;
            }
            if ($grouped[$key]['no_resi_awb'] === null && $noResiAwb !== null) {
                $grouped[$key]['no_resi_awb'] = $noResiAwb;
            }
        }

        $grouped[$key]['qty_unit'] += $qty;
        $grouped[$key]['total_nominal_sj'] += $nominal;

        if ($namaBarang !== '') {
            $shortItem = preg_replace('/\s+-\s+.*$/', '', $namaBarang) ?? $namaBarang;
            $grouped[$key]['items_count'][$shortItem] = ($grouped[$key]['items_count'][$shortItem] ?? 0) + $qty;
        }

        $summaryParts = [];
        foreach ($grouped[$key]['items_count'] as $item => $count) {
            $summaryParts[] = "{$count}x {$item}";
        }
        $grouped[$key]['ket_isi_unit'] = implode(', ', array_slice($summaryParts, 0, 3));
    }

    /**
     * Penjualan per gudang per barang (satu kode barang = satu model + warna) untuk tab Penjualan per Barang.
     * Retur/refund ber-qty minus ikut mengurangi.
     *
     * @param  array<string, string>  $cells
     * @param  array<string, string>  $map
     * @param  array<string, array<string, mixed>>  $items
     */
    protected function accumulateSalesItem(array $cells, array $map, array &$items, ?string $badanUsaha = null, bool $itemsOnly = false): void
    {
        $kodeBarang = $this->cell($cells, $map, 'kode_barang');
        $namaBarang = $this->cell($cells, $map, 'nama_barang');

        if ($kodeBarang === '' && $namaBarang === '') {
            return;
        }

        $kodeGudang = $this->cell($cells, $map, 'kode_gudang');
        $key = $kodeGudang.'|'.($kodeBarang !== '' ? $kodeBarang : $namaBarang);

        if (! isset($items[$key])) {
            [$model, $warna, $isUnit] = ItemName::describe($namaBarang, $this->cell($cells, $map, 'kategori'));

            $items[$key] = [
                'kode_gudang' => $kodeGudang !== '' ? $kodeGudang : '-',
                'nama_gudang' => $itemsOnly ? $this->cell($cells, $map, 'nama_gudang') : ($this->namaGudang($cells, $map, $badanUsaha) ?: null),
                'kode_barang' => $kodeBarang !== '' ? $kodeBarang : '-',
                'nama_barang' => $namaBarang !== '' ? $namaBarang : $kodeBarang,
                'model' => $model !== '' ? $model : $kodeBarang,
                'warna' => $warna,
                'brand' => $this->brand($cells, $map) ?: null,
                'is_unit' => $isUnit,
                'qty' => 0,
                'nominal' => 0.0,
            ];
        }

        $items[$key]['qty'] += (int) ($this->cell($cells, $map, 'qty') ?: 0);
        $items[$key]['nominal'] += (float) ($this->cell($cells, $map, 'nominal') ?: 0);
    }

    /**
     * @param  array<string, string>  $cells
     * @param  array<string, string>  $map
     * @param  array<string, array<string, mixed>>  $grouped
     */
    protected function accumulateDepotRow(array $cells, array $map, array &$grouped, string $sheetName): void
    {
        $noSj = $this->reader->normalizeIdentifier($this->cell($cells, $map, 'no_sj'));
        $namaEkspedisi = trim($this->cell($cells, $map, 'nama_ekspedisi'));
        $noResi = $this->reader->normalizeIdentifier($this->cell($cells, $map, 'no_resi_awb'));

        if ($namaEkspedisi === '' && $noResi !== '') {
            [$resolvedEksp, $resolvedResi] = $this->resolveEkspedisiAndResi($noResi);
            if ($resolvedEksp !== null) {
                $namaEkspedisi = $resolvedEksp;
                $noResi = $resolvedResi ?? '';
            }
        }

        $depo = trim($this->cell($cells, $map, 'depo'));
        $targetSheet = $depo !== '' ? $depo : $sheetName;
        $badanUsaha = trim($this->cell($cells, $map, 'badan_usaha')) ?: null;
        $identifier = $noSj !== '' ? $noSj : $noResi;

        if ($identifier === '') {
            return;
        }

        // No SJ hanya unik di dalam satu badan usaha; pisahkan baris dengan No SJ sama di badan usaha berbeda.
        $buId = $badanUsaha !== null ? app(BadanUsahaResolver::class)->resolveId($badanUsaha) : null;
        $buKey = $buId !== null ? '#'.$buId : BadanUsahaResolver::compact($badanUsaha);
        $key = $targetSheet.'|'.$identifier.'|'.$buKey;

        $qty = (int) ($this->cell($cells, $map, 'qty_unit') !== '' ? $this->cell($cells, $map, 'qty_unit') : 0);
        $koli = (int) ($this->cell($cells, $map, 'qty_koli') !== '' ? $this->cell($cells, $map, 'qty_koli') : 0);
        $berat = (float) ($this->cell($cells, $map, 'berat') !== '' ? $this->cell($cells, $map, 'berat') : 0);
        $nominal = (float) ($this->cell($cells, $map, 'total_nominal_sj') !== '' ? $this->cell($cells, $map, 'total_nominal_sj') : 0);
        $biaya = $this->cell($cells, $map, 'biaya_kirim');

        if (! isset($grouped[$key])) {
            $grouped[$key] = $this->blankShipment($identifier, $noSj, [
                'tanggal_order' => $this->excelDateToDateString($this->cell($cells, $map, 'tanggal_order')),
                'tanggal_kirim' => $this->excelDateToDateString($this->cell($cells, $map, 'tanggal_kirim')),
                'badan_usaha' => $badanUsaha,
                'kode_gudang' => $targetSheet,
                'nama_gudang' => $targetSheet,
                'target_sheet' => $targetSheet,
                'tujuan_dealer' => trim($this->cell($cells, $map, 'tujuan_dealer')) ?: null,
                'alamat_kirim' => trim($this->cell($cells, $map, 'alamat_kirim')) ?: null,
                'nama_kota' => trim($this->cell($cells, $map, 'nama_kota')) ?: null,
                'brand' => trim($this->cell($cells, $map, 'brand')) ?: null,
                'reff_note' => trim($this->cell($cells, $map, 'reff_note')) ?: null,
                'ketentuan_biaya_kirim' => trim($this->cell($cells, $map, 'ketentuan_biaya_kirim')) ?: null,
                'nama_ekspedisi' => $namaEkspedisi !== '' ? $namaEkspedisi : null,
                'no_resi_awb' => $noResi !== '' ? $noResi : null,
                'biaya_kirim' => $biaya !== '' && is_numeric($biaya) ? (float) $biaya : null,
                'status_pembayaran' => trim($this->cell($cells, $map, 'status_pembayaran')) ?: null,
                'status_pengiriman' => trim($this->cell($cells, $map, 'status_pengiriman')) ?: null,
                'ket_isi_unit' => trim($this->cell($cells, $map, 'ket_isi_unit')) ?: null,
            ]);
        }

        $grouped[$key]['qty_unit'] += $qty;
        $grouped[$key]['qty_koli'] += $koli;
        $grouped[$key]['berat'] += $berat;
        $grouped[$key]['total_nominal_sj'] += $nominal;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function blankShipment(string $key, string $noSj, array $overrides): array
    {
        return array_merge([
            'no_sj' => $noSj !== '' ? $noSj : $key,
            'no_trans' => null,
            'no_so' => null,
            'tanggal_order' => null,
            'tanggal_kirim' => null,
            'badan_usaha' => null,
            'kode_gudang' => 'LAINNYA',
            'nama_gudang' => null,
            'target_sheet' => 'LAINNYA',
            'tujuan_dealer' => null,
            'alamat_kirim' => null,
            'nama_kota' => null,
            'brand' => null,
            'reff_note' => null,
            'total_nominal_sj' => 0.0,
            'qty_unit' => 0,
            'qty_koli' => 0,
            'berat' => 0.0,
            'ketentuan_biaya_kirim' => null,
            'nama_ekspedisi' => null,
            'no_resi_awb' => null,
            'biaya_kirim' => null,
            'status_pembayaran' => null,
            'status_pengiriman' => null,
            'ket_isi_unit' => null,
            'items_count' => [],
        ], $overrides);
    }

    /**
     * @param  array<string, string>  $cells
     * @return array<string, string>
     */
    protected function labels(array $cells): array
    {
        $labels = [];

        foreach ($cells as $column => $label) {
            if ($column === '_row') {
                continue;
            }

            $labels[$column] = strtolower(trim($label));
        }

        return $labels;
    }

    /**
     * @param  array<string, string>  $labels
     * @param  array<int, string>  $needles
     */
    protected function findColumn(array $labels, array $needles, bool $exact = false): ?string
    {
        foreach ($labels as $column => $label) {
            foreach ($needles as $needle) {
                if ($exact ? $label === $needle : str_contains($label, $needle)) {
                    return $column;
                }
            }
        }

        return null;
    }

    /**
     * @param  array<string, string>  $cells
     * @param  array<string, string>  $map
     */
    protected function cell(array $cells, array $map, string $field): string
    {
        $column = $map[$field] ?? null;

        if ($column === null) {
            return '';
        }

        return trim((string) ($cells[$column] ?? ''));
    }

    protected function columnIndex(string $letters): int
    {
        $index = 0;

        foreach (str_split($letters) as $letter) {
            $index = ($index * 26) + (ord($letter) - 64);
        }

        return $index;
    }

    public function guessTargetSheet(string $namaGudang, string $kodeGudang): string
    {
        $clean = strtoupper($namaGudang);

        $known = [
            'CIREBON' => 'CIREBON',
            'BANDUNG' => 'BANDUNG',
            'ONLINE' => 'JAKARTA PC',
            'PIK' => 'JAKARTA PIK',
            'JAKARTA' => 'JAKARTA PIK',
            'PURWOKERTO' => 'PURWOKERTO',
            'SURABAYA' => 'SURABAYA',
            'SEMARANG' => 'SEMARANG',
            'MAKASSAR' => 'MAKASSAR',
            'MANADO' => 'MANADO',
            'PALU' => 'PALU',
            'PADANG' => 'PADANG',
            'PEKANBARU' => 'PEKANBARU',
            'PALEMBANG' => 'PALEMBANG',
            'MEDAN' => 'MEDAN',
            'JAMBI' => 'JAMBI',
            'BENGKULU' => 'BENGKULU',
            'LAMPUNG' => 'LAMPUNG',
            'RETUR' => 'RETUR',
            'REFUND' => 'RETUR',
        ];

        foreach ($known as $needle => $sheet) {
            if (str_contains($clean, $needle)) {
                return $sheet;
            }
        }

        return $kodeGudang !== '' ? $kodeGudang : 'LAINNYA';
    }

    protected function excelDateToDateString(mixed $excelDate): ?string
    {
        if ($excelDate === null || $excelDate === '') {
            return null;
        }

        if (is_numeric($excelDate)) {
            $days = (int) $excelDate;
            $timestamp = strtotime("1899-12-30 +{$days} days");

            return $timestamp ? date('Y-m-d', $timestamp) : null;
        }

        $date = date_create((string) $excelDate);

        return $date ? date_format($date, 'Y-m-d') : null;
    }

    /**
     * Parse raw string from Excel "Nomor Resi" column to intelligently separate Expedition and Tracking Number.
     *
     * @return array{0: ?string, 1: ?string} [nama_ekspedisi, no_resi_awb]
     */
    public function resolveEkspedisiAndResi(?string $raw): array
    {
        $raw = trim((string) $raw);
        if ($raw === '' || $raw === '-' || $raw === '0') {
            return [null, null];
        }

        $upper = strtoupper($raw);

        // 1. Kurir internal
        $internalCouriers = ['MOCH ARIP', 'SUJAEDI', 'ANDY'];
        if (in_array($upper, $internalCouriers, true)) {
            return ['INTERNAL ('.$raw.')', null];
        }

        if ($upper === 'REFUND') {
            return ['REFUND', null];
        }

        if ($upper === 'CASH ONLINE') {
            return ['CASH ONLINE', null];
        }

        // 2. Awalan EXPEDISI / EKSPEDISI / EXP / EKSP
        if (preg_match('/^(EXPEDISI|EKSPEDISI|EXP|EKSP)\s+(.*)$/i', $raw, $matches)) {
            $nama = trim($matches[2]);
            $upperNama = strtoupper($nama);
            $canonical = match (true) {
                str_contains($upperNama, 'J&T') || str_contains($upperNama, 'JNT') => 'J&T Express',
                str_contains($upperNama, '21 EXPRESS') || str_contains($upperNama, '21 EXPRES') => '21 EXPRES',
                str_contains($upperNama, 'RAX') => 'RAX',
                str_contains($upperNama, 'KARYA MANDIRI') => 'KARYA MANDIRI',
                str_contains($upperNama, 'SENTRAL CARGO') => 'SENTRAL CARGO',
                str_contains($upperNama, 'WHIDI UTAMA') => 'WHIDI UTAMA',
                str_contains($upperNama, 'TEBA EXPRESS') || str_contains($upperNama, 'TEBA EXPRES') => 'TEBA EXPRESS',
                default => $nama,
            };

            return [$canonical, null];
        }

        // 3. Nama ekspedisi tanpa awalan EXPEDISI
        $knownExpeditions = [
            'PO BERSAUDARA' => 'PO BERSAUDARA',
            'J&T' => 'J&T Express',
            'J&T EXPRESS' => 'J&T Express',
            'J&T-MP' => 'J&T Express',
            'JNT' => 'J&T Express',
            'JNT EXPRESS' => 'J&T Express',
            'JNE' => 'JNE Express',
            'SICEPAT' => 'SiCepat Ekspres',
            '21 EXPRESS' => '21 EXPRES',
            '21 EXPRES' => '21 EXPRES',
            'KARYA MANDIRI' => 'KARYA MANDIRI',
            'SENTRAL CARGO' => 'SENTRAL CARGO',
            'WHIDI UTAMA' => 'WHIDI UTAMA',
            'ID EXPRESS' => 'ID EXPRES',
            'ANTERAJA' => 'Anteraja',
            'WAHANA' => 'Wahana',
            'INDAH CARGO' => 'Indah Cargo',
            'DAKOTA' => 'Dakota Cargo',
            'LION PARCEL' => 'Lion Parcel',
            'LIONEL' => 'LIONEL EXPRESS',
            'TEBA EXPRESS' => 'TEBA EXPRESS',
            'TEBA EXPRES' => 'TEBA EXPRESS',
        ];

        if (isset($knownExpeditions[$upper])) {
            return [$knownExpeditions[$upper], null];
        }

        // 4. Deteksi ekspedisi dari pola prefix nomor resi / AWB
        if (str_starts_with($upper, 'SPXID') || str_starts_with($upper, 'SPX')) {
            return ['Shopee Xpress', $raw];
        }
        if (
            str_starts_with($upper, 'JX') ||
            str_starts_with($upper, 'JP') ||
            str_starts_with($upper, 'JY') ||
            str_starts_with($upper, 'IDB') ||
            str_starts_with($upper, 'ID26') ||
            str_starts_with($upper, 'CM')
        ) {
            return ['J&T Express', $raw];
        }
        if (str_starts_with($upper, 'BLIG') || str_starts_with($upper, 'BLIGO')) {
            return ['Blibli Express', $raw];
        }
        if (str_starts_with($upper, 'GK-')) {
            return ['Gojek', $raw];
        }

        // 5. Default: Nilai adalah nomor resi / AWB
        return [null, $raw];
    }

    /**
     * Ekstrak ekspedisi dan nomor resi dari kolom "Memo Header" ketika laporan tidak punya kolom "Nomor Resi"
     * (mis. order Forstok: "shipping_provider : J&T Express;tracking_number : JY...;" atau memo "21 EXPRESS;RESI ...").
     *
     * @return array{0: ?string, 1: ?string} [nama_ekspedisi, no_resi_awb]
     */
    protected function resolveEkspedisiAndResiFromMemo(?string $memo): array
    {
        $memo = trim((string) $memo);
        if ($memo === '') {
            return [null, null];
        }

        $tracking = null;
        if (preg_match('/tracking_number\s*:\s*([^;]+)/i', $memo, $trackingMatch) === 1) {
            $candidate = trim($trackingMatch[1]);
            if ($candidate !== '' && $candidate !== '-' && $candidate !== '0') {
                $tracking = $candidate;
            }
        }

        $provider = null;
        if (preg_match('/shipping_provider\s*:\s*([^;]+)/i', $memo, $providerMatch) === 1) {
            $candidate = trim($providerMatch[1]);
            if ($candidate !== '' && $candidate !== '-') {
                [$resolvedProvider] = $this->resolveEkspedisiAndResi($candidate);
                $provider = $resolvedProvider ?? $candidate;
            }
        }

        if ($provider !== null || $tracking !== null) {
            if ($provider === null && $tracking !== null) {
                return $this->resolveEkspedisiAndResi($tracking);
            }

            return [$provider, $tracking];
        }

        if (preg_match('/(?:^|;)\s*([^;]+?)\s*;\s*RESI\s+([A-Z0-9\-]+)/i', $memo, $resiMatch) === 1) {
            [$resolvedEksp] = $this->resolveEkspedisiAndResi(trim($resiMatch[1]));

            return [$resolvedEksp, trim($resiMatch[2])];
        }

        return [null, null];
    }
}
