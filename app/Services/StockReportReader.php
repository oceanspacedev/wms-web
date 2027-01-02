<?php

namespace App\Services;

use DateTimeImmutable;

/**
 * Laporan stok ERP:
 * - "[XRSTOK02] Laporan Stock Opname Worksheet": baris saldo per gudang × barang (kolom No terisi) diikuti baris IMEI.
 * - "Mast, Items per Gudang": satu baris saldo per gudang × barang dengan Jenis Item ("S" stok, "F" aktiva tetap).
 * Judul kolom yang diulang per halaman cetak dan baris footer dilewati.
 */
class StockReportReader
{
    /**
     * Judul kolom di laporan => field.
     *
     * @var array<string, string>
     */
    private const HEADERS = [
        'jenis item' => 'item_type',
        'kode' => 'warehouse',
        'kode gudang' => 'warehouse',
        'nama gudang' => 'warehouse_name',
        'kode item' => 'sku',
        'kode stock' => 'sku',
        'nama barang' => 'name',
        'family' => 'brand',
        'sort code' => 'sort_code',
        'saldo akhir' => 'qty',
        'qty akhir' => 'qty',
    ];

    public function __construct(private XlsxReader $reader) {}

    /**
     * Saldo per gudang × barang dan tanggal posisinya; null kalau file bukan laporan stok ERP.
     *
     * @return array{stock_date: ?string, rows: list<array{warehouse: string, warehouse_name: string, sku: string, name: string, brand: string, sort_code: string, qty: int}>}|null
     */
    public function read(string $path): ?array
    {
        $strings = $this->reader->sharedStrings($path);
        $sheets = $this->reader->sheets($path);
        $sheet = reset($sheets);

        if ($sheet === false) {
            return null;
        }

        return $this->readSheet($path, $sheet, $strings);
    }

    /**
     * @param  array<int, string>  $strings
     * @return array{stock_date: ?string, rows: list<array<string, mixed>>}|null
     */
    public function readSheet(string $path, string $sheet, array $strings): ?array
    {
        $map = null;
        $stockDate = null;
        $rows = [];

        foreach ($this->reader->iterateRows($path, $sheet, $strings) as $cells) {
            $rowNumber = (int) ($cells['_row'] ?? 0);
            unset($cells['_row']);

            if ($stockDate === null) {
                $stockDate = $this->extractDate($cells);
            }

            if ($map === null) {
                $map = $this->headerMap($cells);

                if ($map === null && $rowNumber >= 20) {
                    return null;
                }

                continue;
            }

            $value = fn (string $field): string => trim((string) ($cells[$map[$field]] ?? ''));

            if ($map['no'] !== '') {
                // Baris IMEI (tanpa nomor) dan judul kolom yang terulang
                if (! is_numeric($value('no'))) {
                    continue;
                }
            } elseif ($map['item_type'] !== '') {
                // Lewati aktiva tetap (F), baris total, footer, dan judul kolom yang terulang
                if (strtoupper($value('item_type')) !== 'S') {
                    continue;
                }
            } elseif (! is_numeric($value('qty'))) {
                continue;
            }

            if ($value('warehouse') === '' || $value('sku') === '') {
                continue;
            }

            $rows[] = [
                'warehouse' => strtoupper($value('warehouse')),
                'warehouse_name' => $value('warehouse_name'),
                'sku' => $value('sku'),
                'name' => $value('name'),
                'brand' => strtoupper($value('brand')),
                'sort_code' => strtoupper($value('sort_code')),
                'qty' => (int) round((float) $value('qty')),
            ];
        }

        return $map === null ? null : ['stock_date' => $stockDate, 'rows' => $rows];
    }

    /**
     * @param  array<string, string>  $cells
     * @return array<string, string>|null
     */
    public function headerMap(array $cells): ?array
    {
        $map = [];

        foreach ($cells as $column => $label) {
            $label = strtolower(trim((string) $label));

            if ($label === 'no' && ! isset($map['no'])) {
                $map['no'] = $column;
            }

            $field = self::HEADERS[$label] ?? null;

            if ($field !== null && ! isset($map[$field])) {
                $map[$field] = $column;
            }
        }

        foreach (['warehouse', 'sku', 'qty'] as $required) {
            if (! isset($map[$required])) {
                return null;
            }
        }

        return $map + ['no' => '', 'item_type' => '', 'warehouse_name' => '', 'name' => '', 'brand' => '', 'sort_code' => ''];
    }

    /**
     * Ambil tanggal posisi stok dari baris "Per Tanggal: 27/10/2026" atau footer "Printed: 18/12/2026 07:22:28".
     *
     * @param  array<string, string>  $cells
     */
    private function extractDate(array $cells): ?string
    {
        $text = trim((string) ($cells['A'] ?? ''));

        if ($text === '') {
            return null;
        }

        if (preg_match('/(?:Per\s+Tanggal|Printed)\s*:\s*(\d{2}\/\d{2}\/\d{4})/i', $text, $match) === 1) {
            $date = DateTimeImmutable::createFromFormat('!d/m/Y', $match[1]);

            return $date !== false ? $date->format('Y-m-d') : null;
        }

        return null;
    }
}
