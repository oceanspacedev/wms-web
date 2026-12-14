<?php

namespace App\Services;

use App\Models\CsaShipment;
use App\Models\WarehouseMapping;
use Exception;
use Illuminate\Support\Facades\DB;

/**
 * Laporan ERP "[XRSTOK23] Laporan Realisasi Transfer Antar Gudang".
 *
 * - Untuk laporan PT. MEDIA SELULAR INDONESIA: yang masuk Data Pengiriman hanya TO dari gudang pusat (GMJKT) ke
 *   depo GM: satu baris per nomor berakhiran -01 di cabang JAKARTA PIK dengan tujuan "DEPO <KOTA>".
 * - Untuk laporan CV. COMPLETE SELULAR (pola sama dengan PT MSI): hanya TO berakhiran -01 dari gudang pusat retail
 *   (GNRCR, GCACC, GNRPW) ke toko/cabang tujuan; transfer antar toko dan retur tidak masuk, nominal dari kolom Jumlah.
 * - Untuk laporan COMPLETE ONLINE (CS ONLINE): semua TO antar gudang berakhiran -01 masuk ke badan usaha dan
 *   depo "CS ONLINE"; kolom Jumlah boleh kosong (nominal 0) dan brand diambil dari nama item.
 *
 * Sesuai aturan tim gudang, seleksi memakai akhiran nomor, bukan jenis ISSUE/RECEIVE/COMBINED.
 * Baris tanpa nomor transaksi hanya rincian IMEI.
 */
class TransferOrderReportParser
{
    public const ORIGIN_WAREHOUSE = 'GMJKT';

    public const TARGET_SHEET = 'JAKARTA PIK';

    public const BADAN_USAHA = 'PT. MEDIA SELULAR INDONESIA';

    public const COMPLETE_SELULAR_BADAN_USAHA = 'CV. COMPLETE SELULAR';

    public const CS_ONLINE_TARGET_SHEET = 'CS ONLINE';

    public const CS_ONLINE_BADAN_USAHA = 'CS ONLINE';

    /**
     * Gudang pusat retail CV. COMPLETE SELULAR [kode => [nama default, depo default]].
     * Jika sudah terdaftar di WarehouseMapping, nilai dari master mapping yang diprioritaskan.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const COMPLETE_SELULAR_CENTRAL_WAREHOUSES = [
        'GNRCR' => ['GUDANG NASIONAL RETAIL CIREBON', 'CIREBON'],
        'GCACC' => ['GUDANG CIREBON ACCESORIES', 'CIREBON'],
        'GNRPW' => ['GUDANG NASIONAL RETAIL PURWOKERTO', 'PURWOKERTO'],
    ];

    /**
     * Gudang retur/internal yang dikecualikan sebagai tujuan TO untuk CV. COMPLETE SELULAR.
     *
     * @var list<string>
     */
    private const COMPLETE_SELULAR_EXCLUDED_DESTINATIONS = [
        'RETUR',
        'RF',
        'RETSYS',
        'GBARET',
        'GRSUP',
        'RA',
        'GLDU',
    ];

    /**
     * @var list<string>
     */
    private const FREEGIFT_BRAND_TOKENS = ['FREEGIFT', 'GIFT', 'BONUS'];

    public function __construct(
        private XlsxReader $reader,
        private BadanUsahaResolver $badanUsahaResolver,
    ) {}

    /**
     * @param  array<string, string>  $cells
     */
    public function isTitleRow(array $cells): bool
    {
        $text = strtolower(implode(' ', $cells));

        return str_contains($text, 'xrstok23') || str_contains($text, 'realisasi transfer');
    }

    /**
     * @param  array<int, string>  $sharedStrings
     * @return array{
     *     total_raw_rows: int,
     *     total_shipments: int,
     *     by_sheet: array<string, array{total_sj: int, total_qty: int, total_nominal: float}>,
     *     shipments: array<int, array<string, mixed>>
     * }
     */
    public function parse(string $filePath, string $sheetPath, array $sharedStrings): array
    {
        $warehouses = WarehouseMapping::query()
            ->where('is_active', true)
            ->get(['csa_code', 'csa_name', 'target_sheet'])
            ->keyBy('csa_code');

        $depots = $warehouses->filter(
            fn (WarehouseMapping $warehouse): bool => str_starts_with($warehouse->csa_code, 'GM'),
        );

        $originName = $depots->get(self::ORIGIN_WAREHOUSE)?->csa_name ?? self::ORIGIN_WAREHOUSE;
        $addresses = $this->depotAddresses();
        $targetSheetAddresses = [];
        $knownWarehouseNames = null;
        $reportBadanUsaha = null;
        $map = [];
        $rawRowCount = 0;
        $grouped = [];

        foreach ($this->reader->iterateRows($filePath, $sheetPath, $sharedStrings) as $cells) {
            if ($map === []) {
                if ($this->isHeader($cells)) {
                    $map = $this->headerMap($cells);
                } elseif ($reportBadanUsaha === null) {
                    $reportBadanUsaha = $this->detectPreambleBadanUsaha($cells);
                }

                continue;
            }

            $noTo = $this->reader->normalizeIdentifier($this->cell($cells, $map, 'transaksi'));

            if ($noTo === '') {
                continue;
            }

            $rawRowCount++;

            $dari = $this->warehouseCode($this->cell($cells, $map, 'dari'));
            $ke = $this->warehouseCode($this->cell($cells, $map, 'ke'));
            $isCsOnlineRow = $reportBadanUsaha === self::CS_ONLINE_BADAN_USAHA || str_starts_with($dari, 'ON-');
            $isCompleteSelularRow = ! $isCsOnlineRow
                && ($reportBadanUsaha === self::COMPLETE_SELULAR_BADAN_USAHA
                    || isset(self::COMPLETE_SELULAR_CENTRAL_WAREHOUSES[$dari]));

            if ($isCsOnlineRow) {
                if (! str_ends_with($noTo, '-01') || $dari === '' || $ke === '' || $dari === $ke) {
                    continue;
                }

                if (! isset($grouped[$noTo])) {
                    $targetSheetAddresses[self::CS_ONLINE_TARGET_SHEET] ??= $this->targetSheetAddresses(self::CS_ONLINE_TARGET_SHEET);
                    $originWarehouse = $warehouses->get($dari);
                    $destWarehouse = $warehouses->get($ke);
                    $tujuan = $destWarehouse?->csa_name ?: $ke;
                    $tanggalKirim = $this->excelDate($this->cell($cells, $map, 'tgl_kirim'));

                    $grouped[$noTo] = [
                        'no_sj' => $noTo,
                        'no_trans' => explode('-', $noTo)[0],
                        'no_so' => null,
                        'tanggal_order' => $tanggalKirim,
                        'tanggal_kirim' => $tanggalKirim,
                        'tanggal_diterima' => $this->excelDate($this->cell($cells, $map, 'tgl_terima')),
                        'badan_usaha' => self::CS_ONLINE_BADAN_USAHA,
                        'kode_gudang' => $dari,
                        'nama_gudang' => $originWarehouse?->csa_name ?: $dari,
                        'target_sheet' => self::CS_ONLINE_TARGET_SHEET,
                        'tujuan_dealer' => $tujuan,
                        'alamat_kirim' => $targetSheetAddresses[self::CS_ONLINE_TARGET_SHEET][mb_strtoupper(trim($tujuan))] ?? null,
                        'nama_kota' => $destWarehouse?->target_sheet ?: null,
                        'brand' => null,
                        'reff_note' => $this->cell($cells, $map, 'ref_note') ?: null,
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
                        'brand_values' => [],
                    ];
                }
            } elseif ($isCompleteSelularRow) {
                if (! str_ends_with($noTo, '-01')
                    || ! isset(self::COMPLETE_SELULAR_CENTRAL_WAREHOUSES[$dari])
                    || $ke === ''
                    || $ke === $dari
                    || isset(self::COMPLETE_SELULAR_CENTRAL_WAREHOUSES[$ke])
                    || in_array($ke, self::COMPLETE_SELULAR_EXCLUDED_DESTINATIONS, true)) {
                    continue;
                }

                if (! isset($grouped[$noTo])) {
                    [$defaultOriginName, $defaultTargetSheet] = self::COMPLETE_SELULAR_CENTRAL_WAREHOUSES[$dari];
                    $originWarehouse = $warehouses->get($dari);
                    $destWarehouse = $warehouses->get($ke);
                    $targetSheet = (string) ($originWarehouse?->target_sheet ?: $defaultTargetSheet);
                    $targetSheetAddresses[$targetSheet] ??= $this->targetSheetAddresses($targetSheet);
                    $knownWarehouseNames ??= $this->knownWarehouseNames();
                    $tujuan = (string) ($destWarehouse?->csa_name ?: ($knownWarehouseNames[$ke] ?? $ke));
                    $tanggalKirim = $this->excelDate($this->cell($cells, $map, 'tgl_kirim'));

                    $grouped[$noTo] = [
                        'no_sj' => $noTo,
                        'no_trans' => explode('-', $noTo)[0],
                        'no_so' => null,
                        'tanggal_order' => $tanggalKirim,
                        'tanggal_kirim' => $tanggalKirim,
                        'tanggal_diterima' => $this->excelDate($this->cell($cells, $map, 'tgl_terima')),
                        'badan_usaha' => self::COMPLETE_SELULAR_BADAN_USAHA,
                        'kode_gudang' => $dari,
                        'nama_gudang' => (string) ($originWarehouse?->csa_name ?: $defaultOriginName),
                        'target_sheet' => $targetSheet,
                        'tujuan_dealer' => $tujuan,
                        'alamat_kirim' => $targetSheetAddresses[$targetSheet][mb_strtoupper(trim($tujuan))] ?? null,
                        'nama_kota' => $destWarehouse?->target_sheet ?: null,
                        'brand' => null,
                        'reff_note' => $this->cell($cells, $map, 'ref_note') ?: null,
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
                        'brand_values' => [],
                    ];
                }
            } else {
                if (! str_ends_with($noTo, '-01')
                    || $dari !== self::ORIGIN_WAREHOUSE
                    || $ke === self::ORIGIN_WAREHOUSE
                    || ! $depots->has($ke)) {
                    continue;
                }

                if (! isset($grouped[$noTo])) {
                    $kota = (string) $depots[$ke]->target_sheet;
                    $tujuan = 'DEPO '.$kota;
                    $tanggalKirim = $this->excelDate($this->cell($cells, $map, 'tgl_kirim'));

                    $grouped[$noTo] = [
                        'no_sj' => $noTo,
                        'no_trans' => explode('-', $noTo)[0],
                        'no_so' => null,
                        'tanggal_order' => $tanggalKirim,
                        'tanggal_kirim' => $tanggalKirim,
                        'tanggal_diterima' => $this->excelDate($this->cell($cells, $map, 'tgl_terima')),
                        'badan_usaha' => self::BADAN_USAHA,
                        'kode_gudang' => $dari,
                        'nama_gudang' => $originName,
                        'target_sheet' => self::TARGET_SHEET,
                        'tujuan_dealer' => $tujuan,
                        'alamat_kirim' => $addresses[$tujuan] ?? null,
                        'nama_kota' => $kota,
                        'brand' => null,
                        'reff_note' => $this->cell($cells, $map, 'ref_note') ?: null,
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
                        'brand_values' => [],
                    ];
                }
            }

            $hasAmountColumn = isset($map['jumlah']);
            $qty = (int) ($this->cell($cells, $map, 'qty') ?: 0);
            $nominal = $hasAmountColumn ? (float) ($this->cell($cells, $map, 'jumlah') ?: 0) : 0.0;
            $grouped[$noTo]['qty_unit'] += $qty;
            $grouped[$noTo]['total_nominal_sj'] += $nominal;

            // Brand = kata pertama nama barang bernilai terbesar ("TECNO - HP 4G - ..." / "HP SAMSUNG ..." → TECNO / SAMSUNG);
            // hadiah bernilai 0 tidak dihitung. Jika laporan tidak punya kolom Jumlah, bobot memakai qty.
            $words = preg_split('/[\s-]+/', strtoupper($this->cell($cells, $map, 'nama_item')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $brand = ($words[0] ?? '') === 'HP' ? ($words[1] ?? '') : ($words[0] ?? '');

            if ($hasAmountColumn) {
                if ($brand !== '' && $nominal > 0) {
                    $grouped[$noTo]['brand_values'][$brand] = ($grouped[$noTo]['brand_values'][$brand] ?? 0) + $nominal;
                }
            } elseif ($brand !== '' && $qty > 0 && ! in_array($brand, self::FREEGIFT_BRAND_TOKENS, true)) {
                $grouped[$noTo]['brand_values'][$brand] = ($grouped[$noTo]['brand_values'][$brand] ?? 0) + $qty;
            }
        }

        if ($map === []) {
            throw new Exception('Header laporan realisasi TO tidak ditemukan');
        }

        return $this->finalize($grouped, $rawRowCount);
    }

    /**
     * @param  array<string, array<string, mixed>>  $grouped
     * @return array{
     *     total_raw_rows: int,
     *     total_shipments: int,
     *     by_sheet: array<string, array{total_sj: int, total_qty: int, total_nominal: float}>,
     *     shipments: array<int, array<string, mixed>>
     * }
     */
    protected function finalize(array $grouped, int $rawRowCount): array
    {
        $shipments = [];
        $byDepot = [];
        $brandsByRefPrefix = [];

        foreach ($grouped as $noTo => $shipment) {
            arsort($shipment['brand_values']);
            $brand = array_key_first($shipment['brand_values']);
            $grouped[$noTo]['brand'] = $brand;

            if ($brand !== null) {
                $prefix = $this->refPrefix($shipment['reff_note']);
                $brandsByRefPrefix[$prefix][$brand] = ($brandsByRefPrefix[$prefix][$brand] ?? 0) + 1;
            }
        }

        foreach ($grouped as $shipment) {
            // TO yang isinya hanya hadiah: brand mengikuti TO lain dengan awalan Ref.Note yang sama (T-PADANG → TECNO)
            if ($shipment['brand'] === null) {
                $candidates = $brandsByRefPrefix[$this->refPrefix($shipment['reff_note'])] ?? [];
                arsort($candidates);
                $shipment['brand'] = array_key_first($candidates);
            }

            unset($shipment['brand_values']);

            $depot = $shipment['tujuan_dealer'];
            $byDepot[$depot] ??= ['total_sj' => 0, 'total_qty' => 0, 'total_nominal' => 0.0];
            $byDepot[$depot]['total_sj']++;
            $byDepot[$depot]['total_qty'] += $shipment['qty_unit'];
            $byDepot[$depot]['total_nominal'] += $shipment['total_nominal_sj'];

            $shipments[] = $shipment;
        }

        ksort($byDepot);

        return [
            'total_raw_rows' => $rawRowCount,
            'total_shipments' => count($shipments),
            'by_sheet' => $byDepot,
            'shipments' => $shipments,
        ];
    }

    /**
     * Alamat depo diambil dari baris TO terakhir di cabang JAKARTA PIK yang alamatnya sudah diisi.
     *
     * @return array<string, string>
     */
    protected function depotAddresses(): array
    {
        $latestIds = CsaShipment::query()
            ->selectRaw('max(id)')
            ->where('target_sheet', self::TARGET_SHEET)
            ->where('tujuan_dealer', 'like', 'DEPO %')
            ->whereNotNull('alamat_kirim')
            ->where('alamat_kirim', '!=', '')
            ->groupBy('tujuan_dealer');

        return CsaShipment::query()
            ->whereIn('id', $latestIds)
            ->pluck('alamat_kirim', 'tujuan_dealer')
            ->mapWithKeys(fn (string $alamat, string $tujuan): array => [mb_strtoupper(trim($tujuan)) => $alamat])
            ->all();
    }

    /**
     * Alamat tujuan terakhir per target_sheet yang alamatnya sudah diisi.
     *
     * @return array<string, string>
     */
    protected function targetSheetAddresses(string $targetSheet): array
    {
        $latestIds = CsaShipment::query()
            ->selectRaw('max(id)')
            ->where('target_sheet', $targetSheet)
            ->whereNotNull('tujuan_dealer')
            ->where('tujuan_dealer', '!=', '')
            ->whereNotNull('alamat_kirim')
            ->where('alamat_kirim', '!=', '')
            ->groupBy('tujuan_dealer');

        return CsaShipment::query()
            ->whereIn('id', $latestIds)
            ->pluck('alamat_kirim', 'tujuan_dealer')
            ->mapWithKeys(fn (string $alamat, string $tujuan): array => [mb_strtoupper(trim($tujuan)) => $alamat])
            ->all();
    }

    /**
     * Deteksi badan usaha dari baris kop atas laporan TO (sebelum header tabel).
     *
     * @param  array<string, string>  $cells
     */
    protected function detectPreambleBadanUsaha(array $cells): ?string
    {
        $text = strtolower(implode(' ', array_diff_key($cells, ['_row' => true])));

        if (str_contains($text, 'complete online') || str_contains($text, 'cs online')) {
            return self::CS_ONLINE_BADAN_USAHA;
        }

        $title = trim((string) ($cells['A'] ?? ''));

        if ($title === '') {
            return null;
        }

        $resolved = $this->badanUsahaResolver->resolve($title);

        if ($resolved === null) {
            return null;
        }

        return match ($resolved->nama) {
            self::CS_ONLINE_BADAN_USAHA => self::CS_ONLINE_BADAN_USAHA,
            self::COMPLETE_SELULAR_BADAN_USAHA => self::COMPLETE_SELULAR_BADAN_USAHA,
            default => null,
        };
    }

    /**
     * Nama toko/gudang dari upload laporan penjualan sebelumnya untuk melengkapi tujuan TO yang belum ada di master mapping.
     *
     * @return array<string, string>
     */
    protected function knownWarehouseNames(): array
    {
        return DB::table('csa_import_items')
            ->whereNotNull('kode_gudang')
            ->whereNotNull('nama_gudang')
            ->where('nama_gudang', '!=', '')
            ->pluck('nama_gudang', 'kode_gudang')
            ->mapWithKeys(fn (mixed $name, mixed $code): array => [strtoupper(trim((string) $code)) => trim((string) $name)])
            ->all();
    }

    /**
     * @param  array<string, string>  $cells
     */
    protected function isHeader(array $cells): bool
    {
        $labels = array_map(fn (string $label): string => strtolower(trim($label)), array_diff_key($cells, ['_row' => true]));

        return in_array('transaksi', $labels, true) && in_array('jenis', $labels, true) && in_array('ke', $labels, true);
    }

    /**
     * @param  array<string, string>  $cells
     * @return array<string, string>
     */
    protected function headerMap(array $cells): array
    {
        $fields = [
            'transaksi' => 'transaksi',
            'tgl kirim' => 'tgl_kirim',
            'dari' => 'dari',
            'ke' => 'ke',
            'jenis' => 'jenis',
            'tgl terima' => 'tgl_terima',
            'ref.note' => 'ref_note',
            'nama item' => 'nama_item',
            'qty' => 'qty',
            'jumlah' => 'jumlah',
        ];

        $map = [];

        foreach ($cells as $column => $label) {
            $field = $fields[strtolower(trim($label))] ?? null;

            if ($column !== '_row' && $field !== null && ! isset($map[$field])) {
                $map[$field] = $column;
            }
        }

        foreach (['transaksi', 'dari', 'ke', 'jenis', 'qty'] as $required) {
            if (! isset($map[$required])) {
                throw new Exception("Kolom {$required} tidak ditemukan pada laporan realisasi TO");
            }
        }

        return $map;
    }

    protected function refPrefix(?string $reffNote): string
    {
        return strtoupper(trim(explode('-', (string) $reffNote)[0]));
    }

    /**
     * Kode gudang ditulis "[GMPDG   ]" di sisi yang bukan gudang pelapor.
     */
    protected function warehouseCode(string $value): string
    {
        return strtoupper(trim(str_replace(['[', ']'], '', $value)));
    }

    /**
     * @param  array<string, string>  $cells
     * @param  array<string, string>  $map
     */
    protected function cell(array $cells, array $map, string $field): string
    {
        $column = $map[$field] ?? null;

        return $column === null ? '' : trim((string) ($cells[$column] ?? ''));
    }

    protected function excelDate(string $value): ?string
    {
        if ($value === '' || ! is_numeric($value) || (int) $value <= 0) {
            return null;
        }

        return date('Y-m-d', (int) strtotime('1899-12-30 +'.(int) $value.' days'));
    }
}
